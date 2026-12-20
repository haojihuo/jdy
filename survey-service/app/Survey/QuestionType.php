<?php

namespace App\Survey;

/**
 * 题型清单（编辑器、H5、服务端三处共用同一套字符串）。
 */
final class QuestionType
{
    public const RADIO = 'radio';

    public const CHECKBOX = 'checkbox';

    public const SELECT = 'select';

    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const DATE = 'date';

    public const RATING = 'rating';

    public const NPS = 'nps';

    public const SLIDER = 'slider';

    public const MATRIX_RADIO = 'matrix_radio';

    public const MATRIX_CHECKBOX = 'matrix_checkbox';

    public const SORT = 'sort';

    public const FILE = 'file';

    public const CONTACT = 'contact';

    public const SECTION = 'section';

    public const PAGEBREAK = 'pagebreak';

    public const JUDGE = 'judge';

    public const SCALE = 'scale';

    public const NUMBER = 'number';

    public const BLANK = 'blank';

    public const SIGNATURE = 'signature';

    public const ALL = [
        self::RADIO, self::CHECKBOX, self::SELECT, self::TEXT, self::TEXTAREA, self::DATE,
        self::RATING, self::NPS, self::SLIDER, self::MATRIX_RADIO, self::MATRIX_CHECKBOX,
        self::SORT, self::FILE, self::CONTACT, self::SECTION, self::PAGEBREAK,
        self::JUDGE, self::SCALE, self::NUMBER, self::BLANK, self::SIGNATURE,
    ];

    /** 有 options 的题型（单选 / 多选 / 下拉 / 判断 / 量表 / 矩阵列） */
    public const WITH_OPTIONS = [self::RADIO, self::CHECKBOX, self::SELECT, self::JUDGE, self::SCALE, self::MATRIX_RADIO, self::MATRIX_CHECKBOX];

    /** 有 rows 的题型（矩阵行 / 排序项 / 填空项） */
    public const WITH_ROWS = [self::MATRIX_RADIO, self::MATRIX_CHECKBOX, self::SORT, self::BLANK];

    /** 不收集答案的「展示型」 */
    public const DISPLAY_ONLY = [self::SECTION, self::PAGEBREAK];

    /** 答案是单个选项 id 的题型 */
    public const SINGLE_CHOICE = [self::RADIO, self::SELECT, self::JUDGE, self::SCALE];

    /** 可作为显示逻辑 / 跳题来源的题型（答案是选项 id） */
    public const LOGIC_SOURCE = [self::RADIO, self::CHECKBOX, self::SELECT, self::JUDGE, self::SCALE];

    /** 可配置跳题的题型（单一答案） */
    public const JUMP_SOURCE = self::SINGLE_CHOICE;

    /** 考试模式下可设标准答案、自动判分的题型 */
    public const SCORABLE = [self::RADIO, self::SELECT, self::JUDGE, self::CHECKBOX, self::TEXT, self::NUMBER, self::BLANK];

    /** 答案是附件列表的题型 */
    public const WITH_FILES = [self::FILE, self::SIGNATURE];

    public const TEXT_FORMATS = ['text', 'number', 'phone', 'email', 'idcard'];

    public const CONTACT_FIELDS = ['name', 'phone', 'email', 'company'];

    public static function isAnswerable(string $type): bool
    {
        return in_array($type, self::ALL, true) && ! in_array($type, self::DISPLAY_ONLY, true);
    }
}
