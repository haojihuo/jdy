<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Models\SurveyFile;
use App\Models\SurveyIoJob;
use App\Models\SurveyResponse;
use App\Models\SurveyVersion;
use App\Survey\Io\FileLink;
use App\Survey\Io\QuestionSheet;
use App\Survey\PrivacyDigest;
use App\Survey\QuestionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

/** 问卷导入导出（契约 product/68） */
class SurveyIoTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER = ['X-Company-Id' => '2', 'X-User-Id' => '11', 'X-User-Name' => 'm'];

    private const COLLEAGUE = ['X-Company-Id' => '2', 'X-User-Id' => '14', 'X-User-Name' => 'c'];

    private const EMPLOYEE = ['X-Company-Id' => '2', 'X-User-Id' => '12', 'X-User-Name' => 'e'];

    private const OTHER = ['X-Company-Id' => '3', 'X-User-Id' => '30', 'X-User-Name' => 'o'];

    private const API = '/api/v1/survey';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/internal/admin-perm/effective')) {
                return Http::response((int) ($request->data()['user_id'] ?? 0) === 12
                    ? ['permission_level' => 'employee', 'perm_keys' => []]
                    : ['permission_level' => 'admin', 'perm_keys' => ['survey']]);
            }

            return Http::response([], 404);
        });
    }

    // ---------------- 小工具 ----------------

    /** @param  list<array<string, string>>  $rows  列 => 文字 @return array<string, mixed> */
    private function sheet(array $rows, array $more = []): array
    {
        $keys = array_keys(QuestionSheet::COLUMNS);

        return $more + [
            'mode' => 'new', 'file_name' => '满意度.xlsx',
            'questions' => [
                'headers' => array_values(QuestionSheet::header(true)),
                'rows' => array_map(fn ($r, $i) => ['row_no' => $i + 2, 'cells' => array_map(fn ($k) => $r[$k] ?? '', $keys)], $rows, array_keys($rows)),
            ],
        ];
    }

    private function preview(array $body, array $as = self::MEMBER): TestResponse
    {
        return $this->withHeaders($as)->postJson(self::API.'/import/preview', $body);
    }

    private function commit(array $body, array $as = self::MEMBER): TestResponse
    {
        return $this->withHeaders($as)->postJson(self::API.'/import/commit', $body + ['client_token' => 'token-'.str_pad((string) ++$this->seq, 16, '0', STR_PAD_LEFT)]);
    }

    /** @return list<string> */
    private function errors(array $rows, array $more = []): array
    {
        return array_map(fn ($e) => $e['row'].'|'.$e['column'].'|'.$e['message'], $this->preview($this->sheet($rows, $more))->assertOk()->json('data.errors'));
    }

    private function survey(array $questions, array $settings = [], array $schema = [], bool $publish = true, array $as = self::MEMBER): Survey
    {
        $id = $this->withHeaders($as)->postJson(self::API.'/surveys', ['schema' => $schema + ['title' => 't', 'questions' => $questions], 'settings' => $settings])->assertCreated()->json('data.id');
        if ($publish) {
            $this->withHeaders($as)->postJson(self::API."/surveys/$id/publish")->assertOk();
        }

        return Survey::query()->findOrFail($id);
    }

    private function answer(Survey $s, array $answers, array $more = [], ?array $as = null): TestResponse
    {
        $this->travel(6)->seconds(); // 躲开每分钟 12 份的限流

        return $as === null
            ? $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => $answers] + $more)
            : $this->withHeaders($as)->postJson(self::API."/fill/{$s->code}/responses", ['answers' => $answers] + $more);
    }

    private function rev(Survey $s): string
    {
        return (string) $this->withHeaders(self::MEMBER)->getJson(self::API."/surveys/{$s->id}")->json('data.rev');
    }

    /** 导出并读出来：[表名 => [行 => [列字母 => 值]]] @return array<string, array<int, array<string, mixed>>> */
    private function book(string $url, array $as = self::MEMBER): array
    {
        $res = $this->withHeaders($as)->get($url);
        $res->assertOk();

        return self::read($res->baseResponse->getFile()->getPathname());
    }

    public static function read(string $path): array
    {
        $z = new ZipArchive;
        $z->open($path);
        $out = [];
        $names = simplexml_load_string($z->getFromName('xl/workbook.xml'));
        $i = 0;
        foreach ($names->sheets->sheet as $s) {
            $i++;
            $rows = [];
            foreach (simplexml_load_string($z->getFromName("xl/worksheets/sheet$i.xml"))->sheetData->row as $r) {
                $row = [];
                foreach ($r->c as $c) {
                    $col = preg_replace('/\d+/', '', (string) $c['r']);
                    $row[$col] = isset($c->is) ? (string) $c->is->t : 0 + (string) $c->v;
                }
                $rows[(int) $r['r']] = $row;
            }
            $out[(string) $s['name']] = $rows;
        }

        return $out;
    }

    /** 答卷表变成 [表头 => 值] 的行 @return list<array<string, mixed>> */
    private function table(array $sheet): array
    {
        $head = array_shift($sheet);

        return array_map(function ($r) use ($head) {
            $o = [];
            foreach ($head as $c => $h) {
                $o[$h] = $r[$c] ?? null;
            }

            return $o;
        }, array_values($sheet));
    }

    /** 覆盖 21 种题型的一份问卷 @return list<array<string, mixed>> */
    public static function allTypes(): array
    {
        $o = fn (string $p, string ...$l) => array_map(fn ($x, $i) => ['id' => $p.($i + 1), 'label' => $x], $l, array_keys($l));

        return [
            ['id' => 'radio', 'type' => 'radio', 'title' => '是否用过', 'required' => true, 'options' => [...$o('a', '用过', '没用过'), ['id' => 'a3', 'label' => '其他', 'allowInput' => true, 'image' => '/img/x.png']],
                'logic' => ['jumps' => [['optionId' => 'a2', 'to' => 'text'], ['optionId' => 'a3', 'to' => '__end']]], 'exam' => ['score' => 2.5, 'answer' => 'a1', 'explanation' => "第一行\n第二行"]],
            ['id' => 'checkbox', 'type' => 'checkbox', 'title' => '哪些功能', 'options' => $o('b', '表单', '流程', '报表'), 'props' => ['min' => 1, 'max' => 2, 'randomize' => true],
                'logic' => ['show' => ['qid' => 'radio', 'values' => ['a1', 'a3']]], 'exam' => ['score' => 4, 'answer' => ['b1', 'b3'], 'partial' => true]],
            ['id' => 'select', 'type' => 'select', 'title' => '城市', 'options' => $o('c', '北京', '上海')],
            ['id' => 'judge', 'type' => 'judge', 'title' => '判断', 'options' => $o('d', '对', '错'), 'exam' => ['score' => 5, 'answer' => 'd2']],
            ['id' => 'pb', 'type' => 'pagebreak'],
            ['id' => 'sec', 'type' => 'section', 'title' => '说明一', 'props' => ['content' => "正文\n第二段"]],
            ['id' => 'text', 'type' => 'text', 'title' => '手机号', 'props' => ['format' => 'phone', 'maxLength' => 11, 'placeholder' => '例；如;1'], 'exam' => ['score' => 1, 'answer' => ['北京', '北京市']]],
            ['id' => 'textarea', 'type' => 'textarea', 'title' => '建议', 'description' => '随便写', 'props' => ['maxLength' => 500]],
            ['id' => 'blank', 'type' => 'blank', 'title' => '填空', 'rows' => $o('e', '姓', '名', '号'), 'exam' => ['score' => 3, 'answer' => ['e2' => ['小明', '明']]]],
            ['id' => 'number', 'type' => 'number', 'title' => '金额', 'props' => ['min' => 0, 'max' => 99.5, 'decimals' => 2, 'unit' => '元'], 'exam' => ['score' => 1, 'answer' => 3.14]],
            ['id' => 'date', 'type' => 'date', 'title' => '日期', 'props' => ['withTime' => true]],
            ['id' => 'contact', 'type' => 'contact', 'title' => '联系', 'props' => ['fields' => ['name', 'phone', 'company']]],
            ['id' => 'rating', 'type' => 'rating', 'title' => '评分', 'props' => ['max' => 10, 'icon' => 'heart', 'lowLabel' => '差']],
            ['id' => 'scale', 'type' => 'scale', 'title' => '量表', 'options' => $o('f', '低', '中', '高')],
            ['id' => 'nps', 'type' => 'nps', 'title' => 'NPS'],
            ['id' => 'slider', 'type' => 'slider', 'title' => '滑块', 'props' => ['min' => -10, 'max' => 10, 'step' => 0.5, 'unit' => '%']],
            ['id' => 'mr', 'type' => 'matrix_radio', 'title' => '矩阵单', 'rows' => $o('g', '速度', '态度'), 'options' => $o('h', '差', '好')],
            ['id' => 'mc', 'type' => 'matrix_checkbox', 'title' => '矩阵多', 'rows' => $o('i', '早', '晚'), 'options' => $o('j', '茶', '酒')],
            ['id' => 'sort', 'type' => 'sort', 'title' => '排序', 'rows' => $o('k', '价格', '质量', '服务')],
            ['id' => 'file', 'type' => 'file', 'title' => '附件', 'props' => ['maxCount' => 2, 'accept' => 'any']],
            ['id' => 'sign', 'type' => 'signature', 'title' => '签名', 'props' => ['hint' => '本人签']],
        ];
    }

    // ---------------- 题目导入 ----------------

    public function test_template_sample_imports_without_errors(): void
    {
        $b = $this->book(self::API.'/import/template?sample=1');
        $this->assertSame(['题目', '问卷信息', '填写说明'], array_keys($b));
        $this->assertCount(1, $this->book(self::API.'/import/template')['题目']);
        $res = $this->commit($this->fromBook($b))->assertCreated();
        $s = Survey::query()->findOrFail($res->json('data.survey_id'));
        $this->assertSame(['示例：客户满意度调查', 'draft', 8, 11], [$s->title, $s->status, count($s->schema['questions']), $s->owner_id]);
        $this->assertNull($s->published_schema);
        $this->assertSame($s->schema['questions'][5]['id'], $s->schema['questions'][0]['logic']['jumps'][0]['to']);
        $this->assertTrue($s->schema['questions'][1]['options'][3]['allowInput']);
    }

    /** 把导出的文件变回导入请求 */
    private function fromBook(array $b, array $more = []): array
    {
        $rows = $b['题目'];
        $head = array_shift($rows);
        $cols = array_keys($head);

        return $more + [
            'mode' => 'new', 'file_name' => 'x.xlsx',
            'questions' => ['headers' => array_values($head), 'rows' => array_map(fn ($r, $i) => ['row_no' => $i, 'cells' => array_map(fn ($c) => (string) ($r[$c] ?? ''), $cols)], $rows, array_keys($rows))],
            'info' => array_values(array_map(fn ($r) => [$r['A'], (string) ($r['B'] ?? '')], array_slice($b['问卷信息'], 1))),
        ];
    }

    public function test_export_then_import_keeps_every_type(): void
    {
        $this->assertEqualsCanonicalizing(QuestionType::ALL, array_column(self::allTypes(), 'type'));
        $s = $this->survey(self::allTypes(), [], ['exam' => ['enabled' => true, 'timeLimit' => 30, 'passScore' => 12.5, 'reveal' => 'answers'], 'description' => '=开头说明', 'ending' => ['message' => '再见']]);
        $b = $this->book(self::API."/surveys/{$s->id}/questions/export?answers=1");
        // 导回同一份、按原题更新：一个字都不能变（含图片、编号、答案、跳题）
        $this->commit($this->fromBook($b, ['mode' => 'update', 'survey_id' => $s->id, 'base_rev' => $this->rev($s)]))->assertCreated();
        $this->assertEquals($s->schema, $s->fresh()->schema);
        // 导成新问卷：除了编号和图片都一样
        $n = Survey::query()->findOrFail($this->commit($this->fromBook($b))->assertCreated()->json('data.survey_id'));
        $this->assertEquals($s->schema['exam'], $n->schema['exam']);
        $this->assertSame(['=开头说明', '再见'], [$n->schema['description'], $n->schema['ending']['message']]);
        $plain = fn (array $q) => [$q['type'], $q['title'], $q['description'], $q['required'], $q['props'], array_column($q['options'] ?? [], 'label'), array_column($q['rows'] ?? [], 'label'),
            $q['exam']['score'] ?? null, count((array) ($q['exam']['answer'] ?? [])), count($q['logic']['jumps']), count($q['logic']['show']['values'] ?? [])];
        $this->assertEquals(array_map($plain, $s->schema['questions']), array_map($plain, $n->schema['questions']));
        $this->assertSame([], array_intersect(array_column($s->schema['questions'], 'id'), array_column($n->schema['questions'], 'id')));
    }

    public function test_answers_are_left_out_unless_asked(): void
    {
        $s = $this->survey(self::allTypes(), [], ['exam' => ['enabled' => true]]);
        $b = $this->book(self::API."/surveys/{$s->id}/questions/export");
        foreach (['正确答案', '少选给分', '答案解析'] as $h) {
            $this->assertNotContains($h, $b['题目'][1]);
        }
        $this->assertStringNotContainsString('第一行', json_encode($b, JSON_UNESCAPED_UNICODE));
        // 没带答案的文件导回去，原来的答案不能丢
        $this->commit($this->fromBook($b, ['mode' => 'update', 'survey_id' => $s->id, 'base_rev' => $this->rev($s)]))->assertCreated();
        $this->assertEquals($s->schema, $s->fresh()->schema);
    }

    public function test_errors_point_to_row_and_column_and_all_come_at_once(): void
    {
        $e = $this->errors([
            ['no' => '1', 'type' => '单选', 'title' => 'a', 'options' => "甲\n乙", 'jumps' => 'B→第 9 题'],
            ['no' => '2', 'type' => '单选', 'title' => 'b', 'options' => "甲\n乙", 'jumps' => 'A→第 1 题'],
            ['no' => '2', 'type' => '多选', 'title' => '', 'options' => '', 'required' => '也许', 'props' => '最少=5；大小=3；格式'],
            ['no' => '4', 'type' => '地区', 'title' => 'd'],
            ['no' => '5', 'type' => '评分', 'title' => 'e', 'props' => '最高分=6', 'score' => '3', 'show' => '第 6 题=A'],
            ['no' => '6', 'type' => '判断', 'title' => 'f', 'options' => "对\n错\n不知道", 'show' => '第 1 题=丙', 'score' => '1001', 'answer' => 'A、B'],
            ['no' => '', 'type' => '数字', 'title' => str_repeat('长', 501), 'jumps' => 'A→结束', 'answer' => 'abc'],
        ]);
        $want = [
            '2|跳题|没有第 9 题', '3|跳题|要跳到第 1 题，但只能往后跳', '4|题号|题号「2」重复了', '4|题目|没有填题目', '4|选项|没有填选项', '4|必填|「必填」要填 是 或 否',
            '4|题型设置|多选没有「大小」这个设置，可以用：最少、最多、选项随机', '4|题型设置|「格式」要写成 名称=值', '5|题型|不支持题型「地区」，请改成多行文本、跳过这一题，或者改文件',
            '6|题型设置|「最高分」只能填：3、4、5、7、10', '6|分值|评分不能判分，「分值」要空着', '6|显示条件|要看第 6 题的答案，但它不在这一题前面',
            '7|选项|判断题正好要 2 个选项，现在是 3 个', '7|分值|分值要填 0～1000 的数，最多 1 位小数', '7|正确答案|判断只能有 1 个正确答案', '7|显示条件|第 1 题没有选项「丙」',
            '8|题号|没有填题号', '8|题目|「题目」最多 500 字，现在有 501 字', '8|正确答案|数字题的正确答案要填数字', '8|跳题|数字不能设跳题，只有单选、下拉、判断、量表可以',
        ];
        foreach ($want as $w) {
            $this->assertContains($w, $e);
        }
        $this->assertCount(count($want), $e, implode("\n", $e));
        $res = $this->commit($this->sheet([['no' => '1', 'type' => '地区', 'title' => 'x']]))->assertStatus(422)->assertJsonPath('code', 'SURVEY_IMPORT_INVALID');
        $this->assertSame('B', $res->json('data.errors.0.column_letter'));
        $this->assertSame([0, 0], [Survey::query()->count(), SurveyIoJob::query()->count()], '有错就什么都不留');
    }

    public function test_option_references(): void
    {
        $rows = fn (string $a, string $opts = "苹果\n梨、桃\nC\nD") => [['no' => '1', 'type' => '多选', 'title' => 'x', 'options' => $opts, 'answer' => $a]];
        $answer = function (string $a) use ($rows): array {
            $q = Survey::query()->findOrFail($this->commit($this->sheet($rows($a)))->assertCreated()->json('data.survey_id'))->schema['questions'][0];

            return array_keys(array_filter($q['options'], fn ($o) => in_array($o['id'], $q['exam']['answer'], true)));
        };
        $this->assertSame([0, 2], $answer('A、C'));
        $this->assertSame([0, 2], $answer('c，a'));
        $this->assertSame([0, 1, 3], $answer('ABD'));
        $this->assertSame([1], $answer('梨、桃'), '选项原文里带顿号');
        $this->assertSame([0], $answer('苹果'));
        $this->assertStringContainsString('请改用字母', $this->errors($rows('同名', "同名\n同名"))[0]);
        // 字母和原文打架时按字母，并提醒
        $w = $this->preview($this->sheet($rows('B', "B\n甲")))->assertOk()->json('data');
        $this->assertSame([], $w['errors']);
        $this->assertStringContainsString('按字母理解', json_encode($w['warnings'], JSON_UNESCAPED_UNICODE));
    }

    public function test_unsupported_types_need_a_choice(): void
    {
        $rows = [
            ['no' => '1', 'type' => '单选', 'title' => 'a', 'options' => "甲\n乙", 'jumps' => 'A→第 3 题'],
            ['no' => '2', 'type' => '录音', 'title' => 'b', 'options' => 'x'],
            ['no' => '3', 'type' => '地区', 'title' => 'c'],
        ];
        $this->assertCount(2, $this->errors($rows));
        $this->assertSame(['2|跳题|第 3 题选了跳过，但这里还要用它'], $this->errors($rows, ['unsupported' => ['3' => 'textarea', '4' => 'skip']]));
        $ok = $this->commit($this->sheet($rows, ['unsupported' => ['3' => 'skip', '4' => 'textarea']]))->assertCreated();
        $this->assertSame(['radio', 'textarea'], array_column(Survey::query()->findOrFail($ok->json('data.survey_id'))->schema['questions'], 'type'));
    }

    public function test_limits(): void
    {
        $row = fn ($n) => ['no' => (string) $n, 'type' => '单行文本', 'title' => 't'.$n];
        $this->assertSame([], $this->errors(array_map($row, range(1, 200))));
        $this->assertStringContainsString('最多 200 题', $this->errors(array_map($row, range(1, 201)))[0]);
        $this->preview($this->sheet(array_map($row, range(1, 501))))->assertStatus(422)->assertJsonPath('code', 'SURVEY_IMPORT_LIMIT');
        $this->preview($this->sheet([['title' => str_repeat('a', 32768)] + $row(1)]))->assertStatus(422)->assertJsonPath('code', 'SURVEY_IMPORT_LIMIT');
        $opts = fn ($n) => [['no' => '1', 'type' => '下拉', 'title' => 'x', 'options' => implode("\n", array_map(fn ($i) => "选项$i", range(1, $n)))]];
        $this->assertSame([], $this->errors($opts(100)));
        $this->assertStringContainsString('最多 100 个', $this->errors($opts(101))[0]);
        // 追加时和已有的合计
        $s = $this->survey(array_map(fn ($i) => ['type' => 'text', 'title' => "o$i"], range(1, 150)), [], [], false);
        $this->assertStringContainsString('原有 150 题', $this->errors(array_map($row, range(1, 51)), ['mode' => 'append', 'survey_id' => $s->id])[0]);
        foreach ([['questions' => 'x'], ['questions' => ['headers' => ['题型'], 'rows' => [['cells' => [['a' => 1]]]]]], ['questions' => ['headers' => array_fill(0, 31, 'x'), 'rows' => []]]] as $bad) {
            $this->preview($bad + ['mode' => 'new'])->assertStatus(422);
        }
        $this->assertStringContainsString('缺少「题型」', json_encode($this->preview(['mode' => 'new', 'questions' => ['headers' => ['题目'], 'rows' => []]])->assertOk()->json('data.errors'), JSON_UNESCAPED_UNICODE));
    }

    public function test_double_click_imports_once_and_token_is_bound_to_content(): void
    {
        $body = $this->sheet([['no' => '1', 'type' => '单行文本', 'title' => 'a']]) + ['client_token' => 'same-token-000000001'];
        $a = $this->commit($body)->assertCreated()->assertJsonPath('data.replayed', false);
        $b = $this->commit($body)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame($a->json('data.survey_id'), $b->json('data.survey_id'));
        $this->assertSame([1, 1], [Survey::query()->count(), SurveyIoJob::query()->count()]);
        $body['questions']['rows'][0]['cells'][2] = '别的题';
        $this->commit($body)->assertStatus(409)->assertJsonPath('code', 'SURVEY_IMPORT_TOKEN');
        // 同事拿同一个编号也看不到别人导的
        $this->commit(['client_token' => 'same-token-000000001'] + $this->sheet([['no' => '1', 'type' => '单行文本', 'title' => 'a']]), self::COLLEAGUE)->assertStatus(409);
        $s = Survey::query()->first();
        $ap = $this->sheet([['no' => '1', 'type' => '单行文本', 'title' => 'b']], ['mode' => 'append', 'survey_id' => $s->id]) + ['base_rev' => $this->rev($s), 'client_token' => 'same-token-000000002'];
        $this->commit($ap)->assertCreated();
        $this->commit($ap)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertCount(2, $s->fresh()->schema['questions']);
    }

    public function test_permissions(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => 'x']], [], [], true);
        $rows = [['no' => '1', 'type' => '单行文本', 'title' => 'a']];
        $body = $this->sheet($rows, ['mode' => 'append', 'survey_id' => $s->id]) + ['base_rev' => $this->rev($s)];
        $job = $this->commit($body)->assertCreated()->json('data.job_no');
        $before = $s->fresh()->schema;
        $calls = [
            fn ($h) => $this->withHeaders($h)->get(self::API."/surveys/{$s->id}/questions/export"),
            fn ($h) => $this->withHeaders($h)->get(self::API."/surveys/{$s->id}/responses/export"),
            fn ($h) => $this->preview($body, $h),
            fn ($h) => $this->commit($body, $h),
            fn ($h) => $this->withHeaders($h)->postJson(self::API."/surveys/{$s->id}/import/undo", ['job_no' => $job, 'force' => true]),
        ];
        foreach ($calls as $i => $c) {
            $this->assertSame(404, $c(self::OTHER)->status(), "别的企业 #$i");
            $this->assertSame(403, $c(self::EMPLOYEE)->status(), "没有问卷权限的员工 #$i");
        }
        $this->withHeaders(self::EMPLOYEE)->get(self::API.'/import/template')->assertStatus(403);
        $this->commit($this->sheet($rows), self::EMPLOYEE)->assertStatus(403);
        $this->withHeaders(self::MEMBER)->postJson(self::API."/surveys/{$s->id}/import/undo", ['job_no' => str_repeat('0', 32), 'force' => true])->assertStatus(404)->assertJsonPath('code', 'SURVEY_UNDO_GONE');
        $this->assertEquals($before, $s->fresh()->schema);
        // 别的企业的系统编号不认，当新题
        $o = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => 'x']], [], [], false, self::OTHER);
        $id = $this->commit($this->sheet([$rows[0] + ['sys' => "S{$s->id}-q1"]], ['mode' => 'update', 'survey_id' => $o->id]) + ['base_rev' => (string) $this->withHeaders(self::OTHER)->getJson(self::API."/surveys/{$o->id}")->json('data.rev')], self::OTHER)->assertCreated()->json('data.survey_id');
        $this->assertCount(2, Survey::query()->findOrFail($id)->schema['questions']);
    }

    public function test_switches(): void
    {
        config(['survey.import_enabled' => false, 'survey.export_v2_enabled' => false]);
        $s = $this->survey(self::allTypes());
        $this->withHeaders(self::MEMBER)->get(self::API.'/import/template')->assertStatus(404);
        $this->preview($this->sheet([['no' => '1', 'type' => '单行文本', 'title' => 'a']]))->assertStatus(404);
        $this->withHeaders(self::MEMBER)->get(self::API."/surveys/{$s->id}/questions/export")->assertStatus(404);
        $this->withHeaders(self::MEMBER)->getJson(self::API.'/me')->assertJsonPath('data.features.import', false);
        $this->assertSame(['答卷'], array_keys($this->book(self::API."/surveys/{$s->id}/responses/export?format=expanded&stats=1&links=1&meta=1")));
    }

    public function test_responses_limit_what_an_import_may_change(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'radio', 'title' => '旧题', 'options' => [['id' => 'a', 'label' => '甲'], ['id' => 'b', 'label' => '乙']]], ['id' => 'q2', 'type' => 'text', 'title' => '二']]);
        $this->answer($s, ['q1' => 'a'])->assertCreated();
        $up = fn (array $r, array $x = []) => $this->sheet([$r + ['no' => '1', 'type' => '单选', 'title' => '新题目', 'options' => "甲\n乙", 'sys' => "S{$s->id}-q1"]], ['mode' => 'update', 'survey_id' => $s->id, 'base_rev' => $this->rev($s)] + $x);
        $this->commit(['mode' => 'replace'] + $up([]))->assertStatus(422)->assertJsonPath('code', 'SURVEY_IMPORT_MODE');
        $this->assertFalse($this->preview($up([]))->json('data.allowed_modes.replace.ok'));
        $this->commit($up(['type' => '多选']))->assertStatus(422);
        $this->commit($up(['options' => '甲']))->assertStatus(422);
        $this->commit($up(['options' => "甲\n丙"]))->assertStatus(409)->assertJsonPath('code', 'SURVEY_IMPORT_RENAME')->assertJsonPath('data.renames.0.from', '乙');
        $this->assertSame('旧题', $s->fresh()->schema['questions'][0]['title']);
        $this->commit($up(['options' => "丙\n甲\n乙"], []))->assertCreated();
        $q = $s->fresh()->schema['questions'];
        $this->assertSame(['a', 'b'], [$q[0]['options'][1]['id'], $q[0]['options'][2]['id']]);
        $this->assertSame(['新题目', 'q2'], [$q[0]['title'], $q[1]['id']], '文件里没有的题不动');
        $this->assertSame('旧题', $s->fresh()->published_schema['questions'][0]['title'], '没发布之前对外不变');
        $this->commit($up(['options' => "丙\n甲\n丁"], ['accept_renames' => true]))->assertCreated();
        $this->assertSame(['b', '丁'], array_values(array_intersect_key($s->fresh()->schema['questions'][0]['options'][2], ['id' => 1, 'label' => 1])));
    }

    public function test_replace_keeps_look_and_undo_restores(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => '旧']], [], ['cover' => 'https://a.test/c.png', 'theme' => ['color' => '#112233'], 'ending' => ['message' => 'm', 'redirectUrl' => 'https://a.test/']], false);
        $old = $s->schema;
        $body = $this->sheet([['no' => '1', 'type' => '单行文本', 'title' => '新']], ['mode' => 'replace', 'survey_id' => $s->id, 'info' => [['问卷标题', '新标题']]]);
        $this->commit($body + ['base_rev' => 'x'])->assertStatus(409)->assertJsonPath('code', 'SURVEY_EDIT_CONFLICT');
        $this->commit($body)->assertStatus(422);
        $job = $this->commit($body + ['base_rev' => $this->rev($s)])->assertCreated()->json('data.job_no');
        $now = $s->fresh()->schema;
        $this->assertSame(['新标题', '#112233', 'https://a.test/c.png', 'https://a.test/', 1], [$now['title'], $now['theme']['color'], $now['cover'], $now['ending']['redirectUrl'], count($now['questions'])]);
        $this->withHeaders(self::MEMBER)->getJson(self::API."/surveys/{$s->id}")->assertJsonPath('data.last_import.job_no', $job)->assertJsonPath('data.last_import.changed', false);
        // 导入后又改过 → 要确认
        $now['title'] = '又改了';
        $this->withHeaders(self::MEMBER)->putJson(self::API."/surveys/{$s->id}", ['schema' => $now])->assertOk();
        $undo = fn (bool $f) => $this->withHeaders(self::MEMBER)->postJson(self::API."/surveys/{$s->id}/import/undo", ['job_no' => $job, 'force' => $f]);
        $undo(false)->assertStatus(409)->assertJsonPath('code', 'SURVEY_UNDO_CHANGED');
        $undo(true)->assertOk();
        $this->assertEquals($old, $s->fresh()->schema);
        $undo(true)->assertStatus(404)->assertJsonPath('code', 'SURVEY_UNDO_GONE');
        // 导入并发布以后撤销，也要先说清楚
        $j2 = $this->commit($this->sheet([['no' => '1', 'type' => '单行文本', 'title' => 'z']], ['mode' => 'append', 'survey_id' => $s->id, 'base_rev' => $this->rev($s)]))->assertCreated()->json('data.job_no');
        $this->withHeaders(self::MEMBER)->postJson(self::API."/surveys/{$s->id}/publish")->assertOk();
        $this->withHeaders(self::MEMBER)->postJson(self::API."/surveys/{$s->id}/import/undo", ['job_no' => $j2])->assertStatus(409)->assertJsonPath('data.reason', 'published');
    }

    public function test_autosave_conflict(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => 'a']]);
        $rev = $this->rev($s);
        $put = fn (array $b) => $this->withHeaders(self::MEMBER)->putJson(self::API."/surveys/{$s->id}", $b);
        $schema = $s->schema;
        $schema['title'] = '窗口一';
        $next = $put(['schema' => $schema, 'base_rev' => $rev])->assertOk()->json('data.rev');
        $this->assertNotSame($rev, $next);
        $this->assertSame($next, $this->rev($s), '保存返回的和重新读出来的一样');
        $schema['title'] = '窗口二';
        $put(['schema' => $schema, 'base_rev' => $rev])->assertStatus(409)->assertJsonPath('code', 'SURVEY_EDIT_CONFLICT')->assertJsonPath('data.rev', $next);
        $this->assertSame('窗口一', $s->fresh()->title);
        // 上次其实存成功了、浏览器没收到回话又存一遍：内容一样，不算冲突
        $put(['schema' => ['title' => '窗口一'] + $schema, 'base_rev' => $rev])->assertOk()->assertJsonPath('data.rev', $next);
        // 收到新答卷不算改过
        $this->answer($s, ['q1' => 'x'])->assertCreated();
        $put(['schema' => $schema, 'base_rev' => $next])->assertOk();
        // 旧页面不带版本号，照旧能存
        $put(['settings' => ['limit_per' => 'ip']])->assertOk();
    }

    // ---------------- 旧版本、改题型 ----------------

    public function test_changing_type_after_responses_does_not_break_pages(): void
    {
        $q = ['id' => 'q1', 'type' => 'checkbox', 'title' => '选', 'options' => [['id' => 'a', 'label' => '甲'], ['id' => 'b', 'label' => '乙']]];
        $del = ['id' => 'q2', 'type' => 'number', 'title' => '会删掉的题'];
        $s = $this->survey([$q, $del]);
        $this->answer($s, ['q1' => ['a', 'b'], 'q2' => 7])->assertCreated();
        $url = self::API."/surveys/{$s->id}";
        foreach (QuestionType::ALL as $type) {
            if (! QuestionType::isAnswerable($type)) {
                continue;
            }
            $schema = ['title' => 't', 'questions' => [['type' => $type, 'rows' => [['id' => 'r1', 'label' => '行']]] + $q]];
            $this->withHeaders(self::MEMBER)->putJson($url, ['schema' => $schema])->assertOk();
            $this->withHeaders(self::MEMBER)->postJson("$url/publish")->assertOk();
            $rid = SurveyResponse::query()->value('id');
            $r = $this->withHeaders(self::MEMBER)->getJson("$url/responses/$rid")->assertOk();
            $this->assertSame('甲；乙', $r->json('data.texts.q1'), $type);
            $this->assertSame('7', $r->json('data.removed.0.text'));
            $this->withHeaders(self::MEMBER)->getJson("$url/responses")->assertOk();
            $this->withHeaders(self::MEMBER)->getJson("$url/stats?fresh=1")->assertOk()->assertJsonPath('data.questions.0.mismatched', $type === 'checkbox' ? 0 : 1);
            foreach (['simple', 'expanded'] as $f) {
                $this->book("$url/responses/export?format=$f");
            }
        }
        $this->assertSame(range(1, 20), SurveyVersion::query()->orderBy('version')->pluck('version')->all());
        $this->assertSame('checkbox', SurveyVersion::query()->where('version', 1)->first()->schema['questions'][0]['type']);
    }

    public function test_first_publish_after_upgrade_backfills_the_old_version(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => '第一版']]);
        SurveyVersion::query()->delete(); // 功能上线前发布的问卷没有留底
        $this->withHeaders(self::MEMBER)->putJson(self::API."/surveys/{$s->id}", ['schema' => ['title' => 't', 'questions' => [['id' => 'q9', 'type' => 'text', 'title' => '第二版']]]])->assertOk();
        $this->withHeaders(self::MEMBER)->postJson(self::API."/surveys/{$s->id}/publish")->assertOk();
        $this->assertSame([1 => '第一版', 2 => '第二版'], SurveyVersion::query()->get()->mapWithKeys(fn ($v) => [$v->version => $v->schema['questions'][0]['title']])->all());
    }

    // ---------------- 答卷导出 ----------------

    /** @return array{0: Survey, 1: list<string>} */
    private function filled(): array
    {
        $s = $this->survey(self::allTypes());
        $up = function (string $qid, string $name) use ($s): string {
            return $this->postJson("/api/v1/survey-public/{$s->code}/files", ['question_id' => $qid, 'file' => UploadedFile::fake()->image($name)])->assertCreated()->json('data.file_id');
        };
        $files = [$up('file', '=图一.png'), $up('file', '二.png'), $up('sign', 's.png')];
        $this->answer($s, [
            'radio' => 'a1', 'checkbox' => ['b1', 'b3'], 'select' => 'c2', 'judge' => 'd1', 'text' => '13800000001', 'textarea' => "=HYPERLINK(\"x\")\n第二行 <b>&", 'blank' => ['e1' => '张', 'e2' => '三'],
            'number' => 12.35, 'date' => '2026-12-24 08:30', 'contact' => ['name' => '李', 'phone' => '13800000002'], 'rating' => 8, 'scale' => 'f3', 'nps' => 9, 'slider' => -2.5,
            'mr' => ['g1' => 'h2', 'g2' => 'h1'], 'mc' => ['i1' => ['j1', 'j2']], 'sort' => ['k2', 'k1', 'k3'], 'file' => [$files[0], $files[1]], 'sign' => [$files[2]],
        ])->assertCreated();
        // 多附件题提交时没有按填写顺序存（原有行为，按 file_id 出来），测试里摆回上传顺序再比
        $r = $s->responses()->firstOrFail();
        $order = array_flip([$files[0], $files[1]]);
        $answers = $r->answers;
        usort($answers['file'], fn ($a, $b) => $order[$a['file_id']] <=> $order[$b['file_id']]);
        $r->update(['answers' => $answers]);
        $this->answer($s, ['radio' => 'a3', 'number' => 1], ['others' => ['radio' => ['a3' => '朋友介绍']]])->assertCreated();

        return [$s, $files];
    }

    public function test_simple_export(): void
    {
        [$s] = $this->filled();
        $b = $this->book(self::API."/surveys/{$s->id}/responses/export");
        $this->assertSame(['答卷', '统计汇总', '题目对照'], array_keys($b));
        [$r, $r2] = $this->table($b['答卷']);
        $want = ['1. 是否用过' => '用过', '2. 哪些功能' => '表单；报表', '5. 手机号' => '13800000001', '6. 建议' => "'=HYPERLINK(\"x\")\n第二行 <b>&", '7. 填空' => '姓：张；名：三', '8. 金额（单位：元）' => 12.35,
            '9. 日期' => 46380.35416667, '11. 评分' => 8, '13. NPS' => 9, '14. 滑块（单位：%）' => -2.5, '15. 矩阵单' => '速度：好；态度：差', '16. 矩阵多' => '早：茶/酒', '17. 排序' => '质量 > 价格 > 服务', '18. 附件' => "'=图一.png；二.png", '19. 签名' => '已签名', '填写人' => '匿名'];
        foreach ($want as $k => $v) {
            $this->assertSame($v, $r[$k], $k);
        }
        $this->assertSame('其他（朋友介绍）', $r2['1. 是否用过']);
        $this->assertNull($r2['4. 判断']);
        $stats = json_encode($b['统计汇总'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('全部答卷', $stats);
        $this->assertContains(['A' => '合计', 'B' => 12.35], array_values($b['统计汇总']));
    }

    public function test_expanded_export(): void
    {
        [$s, $files] = $this->filled();
        $res = $this->withHeaders(self::MEMBER)->get(self::API."/surveys/{$s->id}/responses/export?format=expanded&links=1&stats=0&origin=".urlencode('https://evil.test'));
        $path = $res->assertOk()->baseResponse->getFile()->getPathname();
        $b = self::read($path);
        $this->assertSame(['答卷', '题目对照'], array_keys($b));
        [$r, $r2] = $this->table($b['答卷']);
        $want = ['1. 是否用过' => '用过', '第 1 题·其他内容' => null, '2. 哪些功能·表单' => 1, '2. 哪些功能·流程' => null, '2. 哪些功能·报表' => 1, '7. 填空·姓' => '张', '7. 填空·号' => null, '10. 联系·姓名' => '李', '10. 联系·单位' => null,
            '15. 矩阵单·速度' => '好', '16. 矩阵多·早·酒' => 1, '16. 矩阵多·晚·茶' => null, '17. 排序·质量（名次）' => 1, '17. 排序·价格（名次）' => 2, '18. 附件·附件1' => "'=图一.png", '18. 附件·附件2' => '二.png'];
        foreach ($want as $k => $v) {
            $this->assertArrayHasKey($k, $r);
            $this->assertSame($v, $r[$k], $k);
        }
        $this->assertArrayNotHasKey('10. 联系·邮箱', $r);
        $this->assertSame(['其他', '朋友介绍'], [$r2['1. 是否用过'], $r2['第 1 题·其他内容']]);

        $z = new ZipArchive;
        $z->open($path);
        $rels = $z->getFromName('xl/worksheets/_rels/sheet1.xml.rels');
        $this->assertStringNotContainsString('evil.test', $rels, '外站地址不能进文件');
        preg_match('#Target="(http://s\.test/survey/stats\?[^"]+)"#', $rels, $m);
        parse_str(parse_url(html_entity_decode($m[1]), PHP_URL_QUERY), $p);
        $this->assertSame($files[0], $p['file']);
        $get = fn (array $q, array $h = self::MEMBER) => $this->withHeaders($h)->get(self::API."/files/{$p['file']}?".http_build_query($q));
        $good = ['exp' => $p['exp'], 'sig' => $p['sig']];
        $get($good)->assertOk();
        $get([])->assertOk();
        $get($good, self::OTHER)->assertStatus(404);
        $get($good, self::EMPLOYEE)->assertStatus(403);
        $get(['exp' => $p['exp'] + 86400] + $good)->assertStatus(403)->assertJsonPath('code', 'SURVEY_LINK_EXPIRED');
        $get(['sig' => 'x'] + $good)->assertStatus(403);
        $get(['exp' => $p['exp']])->assertStatus(403);
        $this->withHeaders(self::MEMBER)->get(self::API."/files/{$files[1]}?".http_build_query($good))->assertStatus(403);
        $this->travel(FileLink::DAYS + 1)->days();
        $get($good)->assertStatus(403)->assertJsonPath('code', 'SURVEY_LINK_EXPIRED');
        $this->assertSame('http://s.test:8080', FileLink::origin('http://s.test:8080'));
    }

    public function test_filters_match_the_list(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'radio', 'title' => 'x', 'options' => [['id' => 'a', 'label' => '甲'], ['id' => 'b', 'label' => '乙']], 'exam' => ['score' => 60, 'answer' => 'a']]], [], ['exam' => ['enabled' => true, 'passScore' => 60]]);
        foreach (['a', 'b', 'a'] as $v) {
            $this->answer($s, ['q1' => $v])->assertCreated();
        }
        SurveyResponse::query()->orderBy('id')->first()->update(['submitted_at' => '2026-01-05 23:59:59']);
        $u = self::API."/surveys/{$s->id}/responses";
        $ids = SurveyResponse::query()->orderBy('id')->pluck('id')->all();
        foreach (['passed=1' => 2, 'passed=0' => 1, 'keyword='.urlencode('乙') => 1, 'from=2026-01-05&to=2026-01-05' => 1, 'from=2026-01-06' => 2, 'passed=1&to=2026-01-31' => 1] as $f => $n) {
            $this->withHeaders(self::MEMBER)->getJson("$u?$f")->assertOk()->assertJsonPath('meta.total', $n);
            $b = $this->book("$u/export?$f");
            $this->assertCount($n + 1, $b['答卷'], $f);
            $this->assertSame(['A' => '份数', 'B' => $n], $b['统计汇总'][4]);
        }
        $this->assertCount(3, $this->book("$u/export?ids={$ids[0]},{$ids[2]}")['答卷']);
        $this->withHeaders(self::MEMBER)->get("$u/export?ids=abc")->assertStatus(422);
        $this->withHeaders(self::MEMBER)->get("$u/export?ids=".implode(',', range(1, 201)))->assertStatus(422);
        $this->withHeaders(self::MEMBER)->get("$u/export?from=2026-13-01")->assertStatus(422);
        // 拿别的问卷的答卷编号来导，导不出来
        $other = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => 'y']], [], [], true, self::OTHER);
        $this->answer($other, ['q1' => '秘密'])->assertCreated();
        $this->assertCount(1, $this->book("$u/export?ids=".SurveyResponse::query()->max('id'))['答卷']);
    }

    public function test_export_covers_old_versions(): void
    {
        $o = [['id' => 'a', 'label' => '满意'], ['id' => 'b', 'label' => '不满意']];
        $s = $this->survey([['id' => 'q1', 'type' => 'checkbox', 'title' => '题一', 'options' => $o], ['id' => 'q2', 'type' => 'text', 'title' => '删掉的']]);
        $this->answer($s, ['q1' => ['a', 'b'], 'q2' => '旧答案'])->assertCreated();
        $save = function (array $qs) use ($s): void {
            $this->withHeaders(self::MEMBER)->putJson(self::API."/surveys/{$s->id}", ['schema' => ['title' => 't', 'questions' => $qs]])->assertOk();
            $this->withHeaders(self::MEMBER)->postJson(self::API."/surveys/{$s->id}/publish")->assertOk();
        };
        $save([['id' => 'q1', 'type' => 'radio', 'title' => '题一', 'options' => [['id' => 'a', 'label' => '很满意'], ['id' => 'c', 'label' => '新']]]]);
        $this->answer($s, ['q1' => 'a'])->assertCreated();
        $b = $this->book(self::API."/surveys/{$s->id}/responses/export");
        [$r1, $r2] = $this->table($b['答卷']);
        $this->assertSame(['满意；不满意', null, '旧答案', 1], [$r1['1. 题一（旧题型：多选）'], $r1['1. 题一'], $r1['原第 2 题. 删掉的（已删除）'], $r1['题目版本']]);
        $this->assertSame(['很满意', null, 2], [$r2['1. 题一'], $r2['1. 题一（旧题型：多选）'], $r2['题目版本']]);
        $this->assertStringContainsString('另有 1 份是改题型之前填的', json_encode($b['统计汇总'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['现在的题', '旧题型', '已删除'], array_column(array_slice($b['题目对照'], 1), 'G'));
    }

    public function test_too_many_too_wide_and_busy(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'number', 'title' => 'x']]);
        $row = ['survey_id' => $s->id, 'company_id' => 2, 'version' => 1, 'answers' => '{"q1":2}', 'duration_sec' => 1, 'submitted_at' => '2026-12-01 00:00:00'];
        foreach (array_chunk(array_fill(0, 5001, $row), 500) as $c) {
            SurveyResponse::query()->insert($c);
        }
        $u = self::API."/surveys/{$s->id}/responses/export";
        $this->withHeaders(self::MEMBER)->get($u)->assertStatus(422)->assertJsonPath('code', 'SURVEY_EXPORT_TOO_MANY')->assertJsonPath('data.total', 5001);
        SurveyResponse::query()->orderBy('id')->first()->delete();
        $b = $this->book($u);
        $this->assertCount(5001, $b['答卷']);
        $this->assertContains(['A' => '合计', 'B' => 10000], array_values($b['统计汇总']));

        $wide = $this->survey(array_map(fn ($i) => ['id' => "m$i", 'type' => 'matrix_checkbox', 'title' => 'm', 'rows' => array_map(fn ($j) => ['label' => "r$j"], range(1, 60)), 'options' => array_map(fn ($j) => ['label' => "c$j"], range(1, 60))], [1]));
        $w = self::API."/surveys/{$wide->id}/responses/export";
        $this->withHeaders(self::MEMBER)->get("$w?format=expanded")->assertStatus(422)->assertJsonPath('code', 'SURVEY_EXPORT_TOO_WIDE');
        $this->withHeaders(self::MEMBER)->get($w)->assertOk();

        $lock = \Illuminate\Support\Facades\Cache::lock('survey-export:2:11', 60);
        $lock->get();
        $this->withHeaders(self::MEMBER)->get($w)->assertStatus(429)->assertJsonPath('code', 'SURVEY_EXPORT_BUSY');
        $lock->release();
        $this->withHeaders(self::MEMBER)->get($w)->assertOk();
    }

    // ---------------- 匿名、设备标识 ----------------

    public function test_anonymous_identity_never_leaves_the_server(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => 'x']]);
        $this->answer($s, ['q1' => '匿名答'], ['device_id' => 'device-anon-0001'])->assertCreated();
        $this->answer($s, ['q1' => '实名答'], ['device_id' => 'device-login-0001'], self::COLLEAGUE)->assertCreated();
        $this->assertSame(['device-anon-0001', '127.0.0.1'], array_values(SurveyResponse::query()->orderBy('id')->first()->only(['device_id', 'ip'])), '库里的旧做法不变');
        $u = self::API."/surveys/{$s->id}/responses";
        $list = $this->withHeaders(self::MEMBER)->getJson($u)->assertOk();
        $this->assertStringNotContainsString('device-anon-0001', $list->getContent());
        [$named, $anon] = $list->json('data');
        $this->assertSame([null, null, null, null, true], [$anon['ip'], $anon['device_id'], $anon['ua'], $anon['user_name'], $anon['anonymous']]);
        $this->assertSame(['127.0.0.1', 'device-login-0001', 'c'], [$named['ip'], $named['device_id'], $named['user_name']]);
        $this->withHeaders(self::MEMBER)->getJson("$u/{$anon['id']}")->assertJsonPath('data.ip', null)->assertJsonPath('data.device_id', null);
        $this->withHeaders(self::MEMBER)->getJson("$u?keyword=127.0.0")->assertJsonPath('meta.total', 1);
        $this->withHeaders(self::MEMBER)->getJson("$u?keyword=device-anon")->assertJsonPath('meta.total', 0);
        [$a, $n] = $this->table($this->book("$u/export?meta=1")['答卷']);
        $this->assertSame([null, null, '匿名'], [$a['IP'], $a['设备标识'], $a['填写人']]);
        $this->assertSame(['127.0.0.1', 'device-login-0001', 'c'], [$n['IP'], $n['设备标识'], $n['填写人']]);
        $this->assertArrayNotHasKey('IP', $this->table($this->book("$u/export")['答卷'])[0]);
        // 问卷后来改成「需登录」，早先匿名填的还是匿名
        $s->fresh()->update(['settings' => ['access' => 'login'] + $s->settings]);
        $this->withHeaders(self::MEMBER)->getJson("$u/{$anon['id']}")->assertJsonPath('data.ip', null);
    }

    public function test_collect_meta_off_stores_nothing_readable_but_limit_once_still_works(): void
    {
        foreach (['none' => [null, null], 'device' => ['h:', null], 'ip' => [null, 'h:'], 'user' => ['h:', null]] as $limit => [$dev, $ip]) {
            $s = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => 'x'], ['id' => 'f', 'type' => 'file', 'title' => 'f']], ['limit_per' => $limit, 'collect_meta' => false]);
            $f = $this->postJson("/api/v1/survey-public/{$s->code}/files", ['question_id' => 'f', 'file' => UploadedFile::fake()->image('a.png')])->json('data.file_id');
            $this->answer($s, ['q1' => 'a', 'f' => [$f]], ['device_id' => 'device-000000001'])->assertCreated();
            $r = $s->responses()->first();
            $this->assertSame([$dev, $ip, null], [$r->device_id === null ? null : substr($r->device_id, 0, 2), $r->ip === null ? null : substr($r->ip, 0, 2), $r->ua], $limit);
            $this->assertStringNotContainsString('device-000000001', json_encode($r->getAttributes()));
            $this->assertNull(SurveyFile::query()->where('file_id', $f)->value('ip'));
            $this->answer($s, ['q1' => 'b'], ['device_id' => 'device-000000001'])->assertStatus($limit === 'none' ? 201 : 409);
            // 按 IP 限填：换设备也不行；按设备限填：换设备可以
            $this->answer($s, ['q1' => 'c'], ['device_id' => 'device-000000002'])->assertStatus($limit === 'ip' ? 409 : 201);
        }
        $this->assertNotSame(PrivacyDigest::make(1, 'device', 'x'), PrivacyDigest::make(2, 'device', 'x'), '不同问卷对不上人');
    }

    public function test_switching_collect_meta_midway_keeps_limit_once(): void
    {
        $s = $this->survey([['id' => 'q1', 'type' => 'text', 'title' => 'x']], ['limit_per' => 'device', 'collect_meta' => true]);
        $set = fn (bool $on) => $this->withHeaders(self::MEMBER)->putJson(self::API."/surveys/{$s->id}", ['settings' => ['limit_per' => 'device', 'collect_meta' => $on]])->assertOk();
        $this->answer($s, ['q1' => 'a'], ['device_id' => 'device-000000001'])->assertCreated();
        $set(false);
        $this->answer($s, ['q1' => 'a'], ['device_id' => 'device-000000001'])->assertStatus(409);
        $this->answer($s, ['q1' => 'a'], ['device_id' => 'device-000000002'])->assertCreated();
        $set(true);
        $this->answer($s, ['q1' => 'a'], ['device_id' => 'device-000000002'])->assertStatus(409);
    }
}
