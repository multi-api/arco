<?php declare(strict_types=1);

namespace Multiapi\Arco;

use Composer\InstalledVersions;

final class Arco
{
    /** Used only when Composer does not know the installed version (e.g. working in the monorepo). */
    public const VERSION = 'dev';
    public const LAMBDA_RUNTIME = 'nodejs24.x';
    /** Regions where Lambda Web Functions is available (2026-10-13). */
    public const REGIONS = ['us-east-1', 'us-east-2', 'us-west-2', 'ap-northeast-1', 'eu-west-1'];
    /**
     * Regions Arco deploys to without Lambda Web Functions (checked 2026-12-13): the web runs in event mode only
     * (`web('event')`, API Gateway in front of a classic function). Aurora DSQL is not there either.
     */
    public const EVENT_ONLY_REGIONS = ['sa-west-1'];
    /**
     * Regions without API Gateway HTTP APIs (CreateApi: "HTTP APIs are not available in this AWS region", seen on
     * 2026-12-14): event web mode puts a REST API in front of the function there (RestWebGateway).
     */
    public const REST_API_REGIONS = ['sa-west-1'];
    public const MAX_PACKAGE_BYTES = 512 * 1024 * 1024;

    private static ?string $version = null;

    /** @return list<string> every region Arco deploys to: the Web Functions regions, then the event-only ones */
    public static function regions(): array
    {
        return [...self::REGIONS, ...self::EVENT_ONLY_REGIONS];
    }

    /** False in an event-only region, where the lambda-web API does not exist. */
    public static function hasWebFunctions(string $region): bool
    {
        return ! in_array($region, self::EVENT_ONLY_REGIONS, true);
    }

    /** False where API Gateway has REST APIs only: event web mode uses a REST API there. */
    public static function hasHttpApis(string $region): bool
    {
        return ! in_array($region, self::REST_API_REGIONS, true);
    }

    /** The installed multiapi/arco version as Composer reports it (e.g. "0.1.1"), without a "v" prefix. */
    public static function version(): string
    {
        if (self::$version === null) {
            $installed = null;
            if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('multiapi/arco')) {
                $installed = InstalledVersions::getPrettyVersion('multiapi/arco');
            }
            self::$version = is_string($installed) && $installed !== '' ? ltrim($installed, 'v') : self::VERSION;
        }
        return self::$version;
    }

    public static function packageRoot(): string
    {
        return dirname(__DIR__);
    }
}
