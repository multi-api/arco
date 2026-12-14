<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Multiapi\Arco\Config\AppConfig;

/**
 * The API Gateway API in front of event web mode's function: an HTTP API (WebGateway) where the region has HTTP APIs,
 * a REST API (RestWebGateway) where it does not (Arco::hasHttpApis()). Both name the API like the app and
 * environment, tag it, and let it invoke the web function's live alias under the same statement id.
 */
interface WebFrontDoor
{
    /**
     * The API Arco made for the environment; `endpoint` is the URL the app answers on, without a trailing slash
     * (a REST API's includes its stage).
     *
     * @return array{id: string, endpoint: string, tags: array<string, string>}|null
     */
    public function find(AppConfig $config): ?array;

    /**
     * Creates or updates the API and the permission letting API Gateway invoke the alias. An API that exists keeps
     * its tags (callers check ownership before calling).
     *
     * @param array<string, string> $tags
     * @return array{id: string, endpoint: string, created: bool}
     */
    public function ensure(AppConfig $config, string $aliasArn, array $tags): array;

    /**
     * Puts $tags on the API (an API taken over with deploy --force).
     *
     * @param array<string, string> $tags
     */
    public function tag(string $apiId, array $tags): void;

    /** Deletes the API and the alias statement; pieces already gone are fine. */
    public function delete(AppConfig $config): void;
}
