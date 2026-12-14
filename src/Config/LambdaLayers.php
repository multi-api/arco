<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

/** layers(): what a Lambda layer version ARN is, and how many a function may carry. */
final class LambdaLayers
{
    /** Lambda's limit of layers per function. */
    public const MAX = 5;
    /** Layers Arco itself puts on its classic functions; they count against MAX. None today. */
    public const OWN = 0;
    /** arn:<partition>:lambda:<region>:<account>:layer:<name>:<version> */
    private const ARN = '/^arn:aws[a-z-]*:lambda:([a-z]{2}(?:-[a-z]+)+-\d+):\d{12}:layer:[A-Za-z0-9_-]{1,140}:[1-9]\d*$/';

    public static function isVersionArn(string $arn): bool
    {
        return preg_match(self::ARN, $arn) === 1;
    }

    /** The region of a layer version ARN; null when it is not one. */
    public static function region(string $arn): ?string
    {
        return preg_match(self::ARN, $arn, $match) === 1 ? $match[1] : null;
    }

    /** The layer's own ARN, without the version: two versions of one layer share it. */
    public static function layerArn(string $arn): string
    {
        return substr($arn, 0, (int) strrpos($arn, ':'));
    }
}
