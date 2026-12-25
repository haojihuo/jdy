<?php

namespace App\Http\Controllers;

use App\Models\Survey;
use App\Models\SurveyFile;
use App\Models\SurveyResponse;
use App\Survey\AnswerFormatter;
use App\Survey\AnswerValidator;
use App\Survey\CodeGenerator;
use App\Survey\ExamAttempt;
use App\Survey\ExamScorer;
use App\Survey\PrivacyDigest;
use App\Survey\QuestionType;
use App\Survey\SurveyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 填写端：公开（survey-public，不鉴权）与需登录（survey/fill，网关鉴权后带租户上下文）两套入口，逻辑同一份。
 */
class FillController extends Controller
{
    public function __construct(private readonly AnswerValidator $validator) {}

    // ---------------- 公开 ----------------

    public function showPublic(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);

        return $this->present($request, $survey, null);
    }

    public function submitPublic(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);
        if ($survey->requiresLogin()) {
            throw new HttpException(401, '该问卷需要登录后填写');
        }

        return $this->submit($request, $survey, null);
    }

    public function uploadPublic(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);
        if ($survey->requiresLogin()) {
            throw new HttpException(401, '该问卷需要登录后填写');
        }

        return $this->upload($request, $survey);
    }

    public function attemptPublic(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);
        if ($survey->requiresLogin()) {
            throw new HttpException(401, '该问卷需要登录后填写');
        }

        return $this->attempt($request, $survey, null);
    }

    // ---------------- 需登录（企业成员） ----------------

    public function attemptAuthed(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);

        return $this->attempt($request, $survey, $this->actor($request, $survey));
    }

    public function showAuthed(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);

        return $this->present($request, $survey, $this->actor($request, $survey));
    }

    public function submitAuthed(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);

        return $this->submit($request, $survey, $this->actor($request, $survey));
    }

    public function uploadAuthed(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);
        $this->actor($request, $survey);

        return $this->upload($request, $survey);
    }

    // ---------------- 共用 ----------------

    private function findByCode(string $code): Survey
    {
        if (! CodeGenerator::isValid($code)) {
            throw new NotFoundHttpException('问卷不存在');
        }
        $survey = Survey::query()->where('code', $code)->first();
        if ($survey === null) {
            throw new NotFoundHttpException('问卷不存在或已删除');
        }
        if (\App\Release\CompanyFrozen::why((int) $survey->company_id) !== null) { // jdy2-freeze: fill —— 不对外说原因
            throw new HttpException(410, '这份问卷暂时打不开，请联系发布问卷的人');
        }

        return $survey;
    }

    /**
     * 登录填写：必须是问卷所属企业的成员（网关已鉴权；这里只核对企业）。
     *
     * @return array{user_id: int, user_name: ?string}
     */
    private function actor(Request $request, Survey $survey): array
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            throw new HttpException(401, '请先登录');
        }
        if ($companyId !== $survey->company_id) {
            throw new HttpException(403, '该问卷仅限发起企业的成员填写，请切换到对应企业后再试');
        }
        $name = (string) $request->headers->get('X-User-Name', '');

        return ['user_id' => $userId, 'user_name' => $name !== '' ? rawurldecode($name) : null];
    }

    /** @param  array{user_id: int, user_name: ?string}|null  $actor */
    private function present(Request $request, Survey $survey, ?array $actor): JsonResponse
    {
        $state = $survey->openState();
        $needLogin = $survey->requiresLogin() && $actor === null;
        $already = false;
        if ($state['open'] && ! $needLogin) {
            $already = $this->alreadySubmitted($survey, $request, $actor) !== null;
        }

        return response()->json(['data' => [
            'survey' => SurveyPresenter::forFill($survey, $state['open'] && ! $needLogin),
            'state' => [
                'open' => $state['open'] && ! $already,
                'reason' => $already ? 'already' : $state['reason'],
                'message' => $already ? '您已经填写过这份问卷，感谢参与' : $state['message'],
                'requires_login' => $survey->requiresLogin(),
                'logged_in' => $actor !== null,
                'need_login' => $needLogin,
            ],
            'me' => $actor === null ? null : ['user_id' => $actor['user_id'], 'user_name' => $actor['user_name']],
            'limits' => [
                'max_file_mb' => (int) config('survey.max_file_mb'),
            ],
        ]]);
    }

    /**
     * 点「开始答题」时领开考令牌（审计 Z-054）。非考试问卷也可以调，返回 token=null。
     *
     * @param  array{user_id: int, user_name: ?string}|null  $actor
     */
    private function attempt(Request $request, Survey $survey, ?array $actor): JsonResponse
    {
        $state = $survey->openState();
        if (! $state['open']) {
            throw new HttpException(409, $state['message'] ?: '问卷当前不可填写');
        }
        $schema = $survey->published_schema ?? [];
        if (! ExamScorer::enabled($schema)) {
            return response()->json(['data' => ['token' => null, 'started_at' => null, 'deadline' => null, 'server_now' => now()->toIso8601String()]]);
        }
        $limit = (int) ($schema['exam']['timeLimit'] ?? 0);
        $who = ExamAttempt::who($actor['user_id'] ?? null, $this->deviceId($request));
        if ($who === null) {
            // 复核 R2-14：既没登录也没有设备标识，开考时间没处记，不发令牌
            throw new HttpException(422, '缺少设备标识，请刷新页面后重试');
        }
        $a = ExamAttempt::issue($survey->id, (int) $survey->published_version, $who, $limit);

        return response()->json(['data' => [
            'token' => $a['token'],
            'started_at' => date(DATE_ATOM, $a['started_at']),
            'deadline' => $limit > 0 ? date(DATE_ATOM, $a['started_at'] + $limit * 60) : null,
            // 填写端用它校正本机时钟，倒计时按服务端时间走
            'server_now' => now()->toIso8601String(),
        ]]);
    }

    /** @param  array{user_id: int, user_name: ?string}|null  $actor */
    private function submit(Request $request, Survey $survey, ?array $actor): JsonResponse
    {
        $state = $survey->openState();
        if (! $state['open']) {
            throw new HttpException(409, $state['message'] ?: '问卷当前不可填写');
        }
        if ($survey->requiresLogin() && $actor === null) {
            throw new HttpException(401, '该问卷需要登录后填写');
        }
        // 复核 R2-14：按设备限填（含匿名问卷配了按用户限填、退化成按设备）时必须带设备标识。
        // 原来不带标识直接跳过限填检查，等于不限次
        $limitPer = (string) ($survey->settings['limit_per'] ?? 'none');
        if (($limitPer === 'device' || ($limitPer === 'user' && $actor === null)) && $this->deviceId($request) === null) {
            throw new HttpException(422, '缺少设备标识，请刷新页面后重试');
        }
        // 这里先查一次只是为了早点回绝、省掉后面的校验；真正算数的是事务里加锁之后的那一次（审计 Z-098）
        if ($this->alreadySubmitted($survey, $request, $actor) !== null) {
            throw new HttpException(409, '您已经填写过这份问卷，感谢参与');
        }

        $rawAnswers = $request->input('answers');
        $rawOthers = $request->input('others');
        $rawAnswers = is_array($rawAnswers) ? $rawAnswers : [];
        $rawOthers = is_array($rawOthers) ? $rawOthers : [];
        $schema = $survey->published_schema ?? [];
        $deviceId = $this->deviceId($request);
        $isExam = ExamScorer::enabled($schema);
        $timeLimit = $isExam ? (int) ($schema['exam']['timeLimit'] ?? 0) : 0;

        // 普通问卷：用时 / 开始时间只是统计参考，沿用填写端报的值
        $duration = max(0, min(86400 * 7, (int) $request->input('duration_sec', 0)));
        $startedAt = is_string($request->input('started_at')) && strtotime($request->input('started_at')) !== false
            ? date('Y-m-d H:i:s', strtotime($request->input('started_at')))
            : null;
        $timedOut = false;
        $who = ExamAttempt::who($actor['user_id'] ?? null, $deviceId);
        if ($isExam) {
            // 审计 Z-054：考试的开考时间只认服务端签发的令牌，用时由服务端算；填写端报的 duration_sec / started_at / timeout 都不可信
            $serverStart = ExamAttempt::verify($request->input('attempt_token'), $survey->id, (int) $survey->published_version, $who);
            if ($serverStart === null && $timeLimit > 0 && (bool) config('survey.exam_require_attempt', true)) {
                throw new HttpException(409, '考试页面已过期或试卷已更新，请刷新页面后重新开始作答');
            }
            if ($serverStart !== null) {
                $elapsed = max(0, now()->getTimestamp() - $serverStart);
                $duration = min(86400 * 7, $elapsed);
                $startedAt = date('Y-m-d H:i:s', $serverStart);
                if ($timeLimit > 0) {
                    $limitSec = $timeLimit * 60;
                    // 「超时自动交卷」（放宽必答、丢弃不合法答案）只在服务端确认时间确实到了才认，
                    // 否则开考几秒就能带着 timeout=true 交空卷；超过时限加宽限期才到的卷一律记为超时
                    $timedOut = ($request->boolean('timeout') && $elapsed >= $limitSec - (int) config('survey.exam_timeout_tolerance_sec', 15))
                        || $elapsed > $limitSec + (int) config('survey.exam_grace_sec', 120);
                }
            }
        }

        $result = $this->validator->validate($schema, $rawAnswers, $rawOthers, $survey->id, $timedOut);
        $exam = ExamScorer::score($schema, $result['answers']);

        $collectMeta = $this->collectsMeta($survey);

        $response = DB::transaction(function () use ($survey, $result, $exam, $timedOut, $actor, $deviceId, $duration, $startedAt, $collectMeta, $request): SurveyResponse {
            /** @var Survey $locked */
            $locked = Survey::query()->lockForUpdate()->find($survey->id);
            // 审计 Z-098：「每人限填一次」必须在拿到问卷行锁之后再判。问卷行锁把同一份问卷的提交串行化，
            // 后到的那个在这里能看到先到的那份答卷；原来在锁外判，两个并发提交都能通过
            if ($this->alreadySubmitted($locked, $request, $actor) !== null) {
                throw new HttpException(409, '您已经填写过这份问卷，感谢参与');
            }
            $max = (int) ($locked->settings['max_responses'] ?? 0);
            if ($max > 0 && $locked->response_count >= $max) {
                throw new HttpException(409, '问卷回收已满，感谢关注');
            }
            $r = SurveyResponse::query()->create([
                'survey_id' => $locked->id,
                'company_id' => $locked->company_id,
                'version' => $locked->published_version,
                'answers' => $result['answers'],
                'others' => $result['others'] === [] ? null : $result['others'],
                'score' => $exam['score'] ?? null,
                'exam_result' => $exam['items'] ?? null,
                'timed_out' => $timedOut,
                'search_text' => $this->searchText($locked->published_schema ?? [], $result['answers'], $result['others']),
                'user_id' => $actor['user_id'] ?? null,
                'user_name' => $actor['user_name'] ?? null,
                'device_id' => $this->storedIdentity($locked, 'device', $deviceId, $actor),
                'ip' => $this->storedIdentity($locked, 'ip', $request->ip(), $actor),
                'ua' => $collectMeta ? mb_substr((string) $request->userAgent(), 0, 500) : null,
                'duration_sec' => $duration,
                'started_at' => $startedAt,
                'submitted_at' => now(),
            ]);
            if ($result['file_ids'] !== []) {
                SurveyFile::query()->where('survey_id', $locked->id)->whereIn('file_id', $result['file_ids'])
                    ->update(['response_id' => $r->id] + ($collectMeta ? [] : ['ip' => null]));
            }
            $locked->response_count = $locked->response_count + 1;
            $locked->last_response_at = now();
            $locked->save();

            return $r;
        });
        // 套餐的答卷数（survey_responses）：超了仍收，只打标记（契约 §3）；记一份，billing 不可用时进待补账
        app(\App\Survey\Billing\SurveyBilling::class)->responseStored($response, (int) ($actor['user_id'] ?? 0));
        if ($isExam) {
            // 交卷成功后清掉「第一次开考时间」，允许多次作答的考试下次重新计时
            ExamAttempt::forget($survey->id, (int) $survey->published_version, $who);
        }

        return response()->json(['data' => [
            'id' => $response->id,
            'submitted_at' => $response->submitted_at->toDateTimeString(),
            'ending' => $schema['ending'] ?? ['message' => '感谢您的参与！'],
            'exam' => ExamScorer::reveal($schema, $result['answers'], $result['others'], $exam, self::canRevealAnswers($survey, $actor)),
            'timed_out' => $timedOut,
        ]], 201);
    }

    /**
     * 交卷后能不能把标准答案和解析发回去（审计 Z-054）。
     * 只有「同一个人确实只能答一次」才发：需登录 + 按用户限填。按设备 / IP 限填或不限次的考试，
     * 交一次卷拿到答案后换个设备标识就能满分重考，所以这些情况降级为只给分数和逐题对错统计。
     *
     * @param  array{user_id: int, user_name: ?string}|null  $actor
     */
    public static function canRevealAnswers(Survey $survey, ?array $actor): bool
    {
        return $actor !== null && $survey->requiresLogin() && (string) ($survey->settings['limit_per'] ?? 'none') === 'user';
    }

    private function upload(Request $request, Survey $survey): JsonResponse
    {
        $state = $survey->openState();
        if (! $state['open']) {
            throw new HttpException(409, $state['message'] ?: '问卷当前不可填写');
        }
        $qid = (string) $request->input('question_id', '');
        $question = null;
        foreach (($survey->published_schema['questions'] ?? []) as $q) {
            if ($q['id'] === $qid && in_array($q['type'], QuestionType::WITH_FILES, true)) {
                $question = $q;
                break;
            }
        }
        if ($question === null) {
            throw new HttpException(422, '该题不接受文件');
        }
        $isSignature = $question['type'] === QuestionType::SIGNATURE;
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw new HttpException(422, '请选择文件');
        }
        $maxMb = $isSignature ? 2 : min((int) config('survey.max_file_mb'), (int) ($question['props']['maxSizeMb'] ?? 10));
        if ($file->getSize() > $maxMb * 1024 * 1024) {
            throw new HttpException(422, "文件不能超过 {$maxMb}MB");
        }
        $mime = (string) $file->getMimeType();
        if (($isSignature || ($question['props']['accept'] ?? 'any') === 'image') && ! str_starts_with($mime, 'image/')) {
            throw new HttpException(422, '只能上传图片');
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if ($ext === '' || ! preg_match('/^[a-z0-9]{1,8}$/', $ext) || in_array($ext, ['php', 'phtml', 'phar', 'sh', 'exe', 'bat', 'cmd', 'js', 'html', 'htm', 'svg'], true)) {
            $ext = 'bin';
        }
        // 同一 IP 对同一问卷未提交的附件不超过 50 个，防刷
        $pending = SurveyFile::query()->where('survey_id', $survey->id)->whereNull('response_id')->where('ip', $request->ip())->count();
        if ($pending >= 50) {
            throw new HttpException(429, '上传过于频繁');
        }
        // 审计 Z-099：容量上限。上面那条「未提交 50 个」带着文件提交一次就清零，可以循环写盘；
        // 这里按问卷、按企业各算一次已占用的总字节数（含未提交的），到顶就不再收
        $size = (int) $file->getSize();
        $capSurvey = (int) config('survey.max_storage_mb_per_survey') * 1048576;
        if ($capSurvey > 0 && (int) SurveyFile::query()->where('survey_id', $survey->id)->sum('size') + $size > $capSurvey) {
            throw new HttpException(507, '该问卷的附件空间已满，请联系问卷发起人');
        }
        $capCompany = (int) config('survey.max_storage_mb_per_company') * 1048576;
        if ($capCompany > 0 && (int) SurveyFile::query()->where('company_id', $survey->company_id)->sum('size') + $size > $capCompany) {
            throw new HttpException(507, '附件空间已满，请联系问卷发起人');
        }

        // 套餐的存储（storage_mb）：不够回 billing 原文 402；billing 不可用时放行
        app(\App\Survey\Billing\SurveyBilling::class)->assertStorage((int) $survey->company_id, $size);

        $fileId = 'f'.date('ymd').Str::lower(Str::random(16));
        $path = "survey/{$survey->company_id}/{$survey->id}/{$fileId}.{$ext}";
        Storage::disk(config('survey.disk'))->putFileAs(dirname($path), $file, basename($path));

        $row = SurveyFile::query()->create([
            'file_id' => $fileId,
            'survey_id' => $survey->id,
            'company_id' => $survey->company_id,
            'question_id' => $qid,
            'path' => $path,
            'name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'size' => (int) $file->getSize(),
            'mime' => $mime,
            'ip' => $request->ip(),
        ]);

        return response()->json(['data' => [
            'file_id' => $row->file_id,
            'name' => $row->name,
            'size' => $row->size,
            'mime' => $row->mime,
        ]], 201);
    }

    /** @param  array{user_id: int, user_name: ?string}|null  $actor */
    private function alreadySubmitted(Survey $survey, Request $request, ?array $actor): ?SurveyResponse
    {
        $limit = (string) ($survey->settings['limit_per'] ?? 'none');
        $q = $survey->responses();
        switch ($limit) {
            case 'user':
                if ($actor === null) {
                    // 匿名问卷配了按用户限填 → 退化为按设备
                    $d = $this->deviceId($request);

                    return $d === null ? null : $q->whereIn('device_id', PrivacyDigest::candidates($survey->id, 'device', $d))->first();
                }

                return $q->where('user_id', $actor['user_id'])->first();
            case 'device':
                $d = $this->deviceId($request);

                return $d === null ? null : $q->whereIn('device_id', PrivacyDigest::candidates($survey->id, 'device', $d))->first();
            case 'ip':
                return $q->whereIn('ip', PrivacyDigest::candidates($survey->id, 'ip', (string) $request->ip()))->first();
            default:
                return null;
        }
    }

    private function collectsMeta(Survey $survey): bool
    {
        return (bool) ($survey->settings['collect_meta'] ?? true);
    }

    /**
     * 设备标识 / IP 存什么。关掉「记录 IP / 设备信息」后不存原值；
     * 只有这份问卷正按它限填一次时，才存一个不可还原的比对码。
     *
     * @param  array{user_id: int, user_name: ?string}|null  $actor
     */
    private function storedIdentity(Survey $survey, string $kind, ?string $value, ?array $actor): ?string
    {
        if ($value === null || $value === '' || $this->collectsMeta($survey)) {
            return $value;
        }
        $limit = (string) ($survey->settings['limit_per'] ?? 'none');
        $needed = $limit === $kind || ($kind === 'device' && $limit === 'user' && $actor === null);

        return $needed ? PrivacyDigest::make($survey->id, $kind, $value) : null;
    }

    /**
     * 文本类答案拼成一段给关键字搜索（JSON 列里中文被转义成 \uXXXX，LIKE 搜不到）。
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $answers
     * @param  array<string, array<string, string>>  $others
     */
    private function searchText(array $schema, array $answers, array $others): ?string
    {
        $parts = [];
        foreach ($schema['questions'] ?? [] as $q) {
            if (! array_key_exists($q['id'], $answers)) {
                continue;
            }
            $t = AnswerFormatter::toText($q, $answers[$q['id']], $others[$q['id']] ?? []);
            if ($t !== '') {
                $parts[] = $t;
            }
        }
        $s = implode(' | ', $parts);

        return $s === '' ? null : mb_substr($s, 0, 4000);
    }

    private function deviceId(Request $request): ?string
    {
        $d = (string) ($request->input('device_id') ?? $request->query('device_id') ?? $request->headers->get('X-Device-Id', ''));
        $d = trim($d);

        return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $d) ? $d : null;
    }
}
