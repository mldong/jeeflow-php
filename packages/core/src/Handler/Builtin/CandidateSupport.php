<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Domain\FlowData;
use Jeeflow\Core\Model\TaskModel;

/**
 * 内置候选人处理器共用工具（对齐 Java CandidateSupport，issues/260）。
 */
final class CandidateSupport
{
    private function __construct() {}

    /**
     * 字符串按英文逗号拆；数组／集合逐元素读取，元素不二次拆逗号。
     * trim 后只丢真空值，'0' 与数字 0 均归一为合法字符串 '0'。
     *
     * @return string[]
     */
    public static function splitValues(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_array($value)) {
            $tokens = $value;
        } elseif ($value instanceof \Traversable) {
            try {
                $tokens = iterator_to_array($value, false);
            } catch (\Throwable) {
                return [];
            }
        } elseif (is_scalar($value) || $value instanceof \Stringable) {
            $tokens = explode(',', (string) $value);
        } else {
            return [];
        }

        $values = [];
        foreach ($tokens as $token) {
            $normalized = self::normalize($token);
            if ($normalized !== null && !in_array($normalized, $values, true)) {
                $values[] = $normalized;
            }
        }
        return $values;
    }

    /** 对 Provider 返回的用户 ID 做 trim、丢空、首次顺序去重。 @return string[] */
    public static function normalizeIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            $id = self::normalize($value);
            if ($id !== null && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * 四档字段查找（顺序即优先级）：
     *  1. f_<nodeKey>；2. <nodeKey>；3. # 右半先裸名再 f_；4. _数字 base 先 f_ 再裸名。
     * 键存在即命中，值为 null 也命中，不回退下一档。
     */
    public static function findFieldValue(?FlowData $args, string $nodeKey): mixed
    {
        if ($args === null || $nodeKey === '') {
            return null;
        }
        if ($args->has('f_' . $nodeKey)) {
            return $args->get('f_' . $nodeKey);
        }
        if ($args->has($nodeKey)) {
            return $args->get($nodeKey);
        }
        $hash = strrpos($nodeKey, '#');
        if ($hash !== false) {
            $field = substr($nodeKey, $hash + 1);
            if ($field !== '' && $args->has($field)) {
                return $args->get($field);
            }
            if ($field !== '' && $args->has('f_' . $field)) {
                return $args->get('f_' . $field);
            }
        }
        if (preg_match('/^(.+?)_(\d+)$/', $nodeKey, $matches) === 1) {
            $base = $matches[1];
            if ($args->has('f_' . $base)) {
                return $args->get('f_' . $base);
            }
            if ($args->has($base)) {
                return $args->get($base);
            }
        }
        return null;
    }

    /** 是否配置了候选源；用于区分“未配置”与“配置后解析为空”。 */
    public static function hasCandidateSource(?TaskModel $taskModel): bool
    {
        if ($taskModel === null) {
            return false;
        }
        foreach (['candidateUsers', 'candidateGroups', 'candidatePosts', 'candidateDeptIds'] as $key) {
            if (self::splitValues($taskModel->getExt()->get($key)) !== []) {
                return true;
            }
        }
        return trim((string) ($taskModel->getCandidateHandler() ?? '')) !== '';
    }

    private static function normalize(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_resource($value)) {
            return null;
        }
        if (is_object($value) && !$value instanceof \Stringable) {
            return null;
        }
        $token = trim((string) $value);
        return $token === '' ? null : $token;
    }
}
