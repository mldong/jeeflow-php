<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler\Builtin;

use Jeeflow\Core\Execution;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\PostUserProviderInterface;

/**
 * 表单指定岗位处理器的共用取数档（对齐 Java FormPostAssignSupport，issues/259）。
 *
 * 字段查找复用 issues/254 的四档并集；岗位编码与最终 userId 均按首次出现顺序严格去重。
 * 字段缺失／值为空／岗位无成员／SPI 未注册／节点未设置 ⇒ null，不抛异常。
 */
final class FormPostAssignSupport
{
    private function __construct() {}

    public static function resolve(Execution $execution): ?string
    {
        $nodeKey = $execution->getNodeModel()?->getName();
        if ($nodeKey === null || $nodeKey === '') {
            return null;
        }

        $postCodes = self::postCodes(
            FormUserDeptAssignmentHandlerBase::findFormUserFieldValue($execution->getArgs(), $nodeKey)
        );
        if ($postCodes === []) {
            return null;
        }

        $provider = ServiceContext::find(PostUserProviderInterface::class);
        if ($provider === null) {
            return null;
        }

        $userIds = [];
        foreach ($postCodes as $postCode) {
            try {
                $members = $provider->findByPost($postCode);
            } catch (\Throwable) {
                continue;
            }
            foreach ($members as $member) {
                $userId = self::normalize($member);
                if ($userId !== null && !in_array($userId, $userIds, true)) {
                    $userIds[] = $userId;
                }
            }
        }

        return $userIds === [] ? null : implode(',', $userIds);
    }

    /**
     * 字符串按英文逗号拆；数组／集合逐元素读取，元素不二次拆逗号。
     *
     * @return string[]
     */
    private static function postCodes(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_array($value)) {
            $tokens = $value;
        } elseif ($value instanceof \Traversable) {
            $tokens = iterator_to_array($value, false);
        } elseif (is_scalar($value) || $value instanceof \Stringable) {
            $tokens = explode(',', (string) $value);
        } else {
            return [];
        }

        $postCodes = [];
        foreach ($tokens as $token) {
            $postCode = self::normalize($token);
            if ($postCode !== null && !in_array($postCode, $postCodes, true)) {
                $postCodes[] = $postCode;
            }
        }
        return $postCodes;
    }

    /** trim 后只丢真空值；'0' 与数字 0 均归一为合法字符串 '0'。 */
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
