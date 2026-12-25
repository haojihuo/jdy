<?php

namespace App\Http\Controllers;

use App\Docgen\DocgenRecordWriter;
use App\Docgen\DocgenWriteRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * jdy2 overlay 新增文件：单据生成（docgen-service）回写已有记录的内部入口。只认内部口令（RequireDocgenToken）。
 *
 *   PATCH /api/v1/internal/docgen/instances/fields
 *     请求体 {company_id, system_id, column_id, definition_id, record_id, set: {字段 code: 值}}
 *     definition_id 是这个栏目现在发布的表单定义（字段是不是只读、是什么类型按它查）。
 *     成功 200 {ok: true, changed: [真的改了的字段 code], unchanged: [本来就是这个值的]}
 *     404 DOCGEN_NOT_FOUND    记录不在这个栏目里，或者已经删了
 *     422 DOCGEN_INVALID      字段不能回写、值对不上、定义不是这个栏目的（reason: field / value / definition）
 *     503 DOCGEN_UNAVAILABLE  别的错，可以原样重试
 *
 * 企业号写在请求体里：这个入口不经过网关，没有登录人，调用方是替企业干活的后台程序。
 * 它不判断锁定、不启动审批、不同步审批快照、不推消息，不能新建和删除，只能写主表的只读字段
 * （见 DocgenRecordWriter）。同样的请求再发一遍结果一样（值已经是这个值就什么都不改）。
 *
 *   PATCH /api/v1/internal/docgen/instances/rows      「跟随来源」用：按来源标识列找到子表里的行，只改这些行的某几列
 *     请求体 {company_id, system_id, column_id, definition_id, record_id, subform_id, key_code,
 *             rows: [{key: 来源单据的记录号, set: {列 code: 值}}]}        rows 可以是空的（只想读回这张子表现在的行）
 *     成功 200 {ok: true, rows: [{key, matched: 找到几行, changed: [真的改了的列 code]}], lines: [这张子表改完以后每一行的值]}
 *     404 / 422 / 503 同上。不加行、不删行、不动主表；一行都没找到不算错（matched = 0）。
 */
class DocgenWritebackController extends Controller
{
    public function fields(Request $request, DocgenRecordWriter $writer): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'company_id' => ['required', 'integer', 'min:1'],
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'definition_id' => ['required', 'integer', 'min:1'],
            'record_id' => ['required', 'string', 'regex:/^[0-9a-fA-F]{24}$/'],
            'set' => ['required', 'array', 'min:1', 'max:'.DocgenRecordWriter::MAX_FIELDS],
        ]);
        if ($v->fails()) {
            return response()->json(['code' => 'DOCGEN_INVALID', 'reason' => 'request', 'message' => $v->errors()->first()], 422);
        }
        $set = $request->input('set');
        if (! is_array($set) || array_is_list($set)) {
            return response()->json(['code' => 'DOCGEN_INVALID', 'reason' => 'request', 'message' => 'set 要是「字段标识 => 值」的对象'], 422);
        }
        $companyId = (int) $request->input('company_id');

        try {
            $result = $writer->writeRootFields(
                $companyId,
                (int) $request->input('system_id'),
                (int) $request->input('column_id'),
                (int) $request->input('definition_id'),
                strtolower((string) $request->input('record_id')),
                $set,
            );
        } catch (\App\Jdy2Counter\CounterRejected $e) { // jdy2-counter: 不够扣、正在处理：带上原因，调用方照原来的失败处理
            return $e->status() === 422 ? response()->json(['code' => 'DOCGEN_INVALID', 'reason' => 'value', 'message' => $e->getMessage()], 422)
                : response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'reason' => $e->reason, 'message' => $e->getMessage()], 503);
        } catch (DocgenWriteRejected $e) {
            return $e->reason === DocgenWriteRejected::NOT_FOUND
                ? response()->json(['code' => 'DOCGEN_NOT_FOUND', 'reason' => $e->reason, 'message' => $e->getMessage()], 404)
                : response()->json(['code' => 'DOCGEN_INVALID', 'reason' => $e->reason, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('docgen.internal.writeback_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => '回写失败，请稍后重试'], 503);
        }

        return response()->json(['ok' => true] + $result);
    }

    public function rows(Request $request, DocgenRecordWriter $writer): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'company_id' => ['required', 'integer', 'min:1'],
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'definition_id' => ['required', 'integer', 'min:1'],
            'record_id' => ['required', 'string', 'regex:/^[0-9a-fA-F]{24}$/'],
            'subform_id' => ['required', 'string', 'max:100'],
            'key_code' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_]{0,63}$/'],
            'rows' => ['present', 'array', 'max:'.DocgenRecordWriter::MAX_ROWS],
            'rows.*.key' => ['required', 'string', 'regex:/^[0-9a-fA-F]{24}$/'],
            'rows.*.set' => ['present', 'array', 'max:'.DocgenRecordWriter::MAX_ROW_COLUMNS],
        ]);
        if ($v->fails()) {
            return response()->json(['code' => 'DOCGEN_INVALID', 'reason' => 'request', 'message' => $v->errors()->first()], 422);
        }
        $companyId = (int) $request->input('company_id');
        $rows = [];
        foreach ((array) $request->input('rows') as $row) {
            $rows[] = ['key' => strtolower((string) ($row['key'] ?? '')), 'set' => is_array($row['set'] ?? null) ? $row['set'] : []];
        }

        try {
            $result = $writer->patchRows(
                $companyId,
                (int) $request->input('system_id'),
                (int) $request->input('column_id'),
                (int) $request->input('definition_id'),
                strtolower((string) $request->input('record_id')),
                (string) $request->input('subform_id'),
                (string) $request->input('key_code'),
                $rows,
            );
        } catch (\App\Jdy2Counter\CounterRejected $e) { // jdy2-counter: 不够扣、正在处理：带上原因，调用方照原来的失败处理
            return $e->status() === 422 ? response()->json(['code' => 'DOCGEN_INVALID', 'reason' => 'value', 'message' => $e->getMessage()], 422)
                : response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'reason' => $e->reason, 'message' => $e->getMessage()], 503);
        } catch (DocgenWriteRejected $e) {
            return $e->reason === DocgenWriteRejected::NOT_FOUND
                ? response()->json(['code' => 'DOCGEN_NOT_FOUND', 'reason' => $e->reason, 'message' => $e->getMessage()], 404)
                : response()->json(['code' => 'DOCGEN_INVALID', 'reason' => $e->reason, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('docgen.internal.rows_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => '更新失败，请稍后重试'], 503);
        }

        return response()->json(['ok' => true] + $result);
    }
}
