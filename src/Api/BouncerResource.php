<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Api;

use ErnestDefoe\Bouncer\Agents;
use ErnestDefoe\Bouncer\ClientIp;
use ErnestDefoe\Bouncer\Console\MapCommand;
use ErnestDefoe\Bouncer\Geo\Countries;
use ErnestDefoe\Bouncer\Geo\Ledger;
use ErnestDefoe\Bouncer\Geo\Storage;
use ErnestDefoe\Bouncer\Job\RefreshNetworks;
use ErnestDefoe\Bouncer\Log;
use ErnestDefoe\Bouncer\Network\Networks;
use ErnestDefoe\Bouncer\Network\Updater;
use ErnestDefoe\Bouncer\Robots;
use ErnestDefoe\Bouncer\Settings;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\Resource\AbstractResource;
use Flarum\Extension\ExtensionManager;
use Flarum\Http\UrlGenerator;
use Flarum\Queue\RoutingQueue;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * The admin page's actions under /api/bouncer, admins only. None is a record,
 * so each is a custom endpoint, as core does for its own non-CRUD actions:
 *
 *  - GET  /status       the overview: the week by action, the busiest bots,
 *                       the address Bouncer sees for the admin (a private one
 *                       means the proxy isn't passing visitors' addresses on),
 *                       the network lists' age and the robots.txt it adds to;
 *  - POST /networks     rebuild the network lists soon, answering at once;
 *  - GET  /networks     how that rebuild went;
 *  - GET  /robots-check the forum's own robots.txt and ai.txt fetched from
 *                       outside, as a crawler would (the only address ever
 *                       fetched is the forum's own configured URL);
 *  - GET  /map          the map's totals for filter[days]=1, 7 or 30, as the
 *                       scheduler last added them up;
 *  - GET  /map/country  one country's dossier (filter[code]=DE, filter[days]=7);
 *  - GET  /map/world    the country outlines, cached by the browser;
 *  - POST /map/download fetch DB-IP's country file soon; GET: how that went.
 *
 * @extends AbstractResource<object>
 */
class BouncerResource extends AbstractResource
{
    // Built on every API request: constructors only, no queries or settings reads.
    public function __construct(
        protected Log $log,
        protected ClientIp $clientIp,
        protected Networks $networks,
        protected Robots $robots,
        protected Settings $settings,
        protected ExtensionManager $extensions,
        protected Cache $cache,
        protected Queue $queue,
        protected UrlGenerator $url,
        protected Client $http,
        protected Ledger $ledger,
        protected Countries $countries,
        protected Storage $storage,
    ) {
    }

    public function type(): string
    {
        return 'bouncer';
    }

    /** No record ids: every path here names an action. */
    public function id(BaseContext $context): ?string
    {
        return null;
    }

    public function endpoints(): array
    {
        return [
            Endpoint::make('status')->route('GET', '/status')->admin()
                ->action(fn (Context $context) => $this->status($context)),
            Endpoint::make('refresh')->route('POST', '/networks')->admin()
                ->action(fn () => $this->refresh())
                ->response(fn (Context $context, array $state) => new JsonResponse($state, isset($state['error']) ? 429 : 202)),
            Endpoint::make('refreshState')->route('GET', '/networks')->admin()
                ->action(fn () => $this->cache->get(RefreshNetworks::STATE) ?? ['state' => 'idle']),
            Endpoint::make('robotsCheck')->route('GET', '/robots-check')->admin()
                ->action(fn () => $this->robotsCheck()),
            Endpoint::make('map')->route('GET', '/map')->admin()
                ->action(fn (Context $context) => $this->map($context)),
            Endpoint::make('mapCountry')->route('GET', '/map/country')->admin()
                ->action(fn (Context $context) => $this->ledger->country(
                    preg_match('/^([A-Z]{2}|--)$/', (string) ($context->request->getQueryParams()['filter']['code'] ?? ''), $m) ? $m[1] : '--',
                    self::days($context)
                )),
            Endpoint::make('mapWorld')->route('GET', '/map/world')->admin()
                ->action(fn () => $this->storage->world())
                ->response(fn (Context $context, array $world) => new JsonResponse($world, 200, ['Cache-Control' => 'private, max-age=604800'])),
            Endpoint::make('mapDownload')->route('POST', '/map/download')->admin()
                ->action(function () {
                    $this->cache->put(MapCommand::REQUESTED, 1, 3600);
                    $this->cache->put(MapCommand::STATE, ['state' => 'waiting', 'at' => time()], 3600);

                    return ['state' => 'waiting'];
                })
                ->response(fn (Context $context, array $state) => new JsonResponse($state, 202)),
            Endpoint::make('mapDownloadState')->route('GET', '/map/download')->admin()
                ->action(fn () => $this->cache->get(MapCommand::STATE) ?? ['state' => 'idle']),
        ];
    }

    public function fields(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    protected function status(Context $context): array
    {
        $request = $context->request;
        $ip = $this->clientIp->resolve($request);

        return [
            'you' => [
                'ip' => $ip,
                'remote' => (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
                'public' => ClientIp::isPublic($ip),
                // What this request carried, so the admin can see which header their proxy sets.
                'headers' => array_filter([
                    'x-forwarded-for' => mb_substr($request->getHeaderLine('X-Forwarded-For'), 0, 200),
                    'x-real-ip' => mb_substr($request->getHeaderLine('X-Real-IP'), 0, 60),
                ]),
            ],
            'networks' => $this->networks->info() + ['configured' => Updater::asns($this->settings)],
            'defaultAsns' => Updater::DEFAULT_ASNS,
            'bots' => $this->log->topBots(),
            'catalogue' => array_map(fn (string $key, array $bot) => [
                'key' => $key,
                'name' => $bot[0],
                'operator' => $bot[1],
                'kind' => $bot[2],
                'blockedByDefault' => $bot[3],
                'robotsOnly' => $bot[4] === [],
            ], array_keys(Agents::BOTS), Agents::BOTS),
            'days' => $this->log->week(),
            'robots' => $this->robots->robotsTxt(null),
            'turnstileAvailable' => $this->extensions->isEnabled('flectar-turnstile') || $this->extensions->isEnabled('blomstra-turnstile'),
            'turnstileReady' => $this->settings->get('challenge') !== 'turnstile' || $this->settings->turnstile() !== null,
            'apcu' => function_exists('apcu_enabled') && apcu_enabled(),
        ];
    }

    /**
     * One refresh at a time. A queue worker runs it straight away. With no
     * worker (the sync queue) it would run inside this request, longer than
     * a web request may last, so the scheduler's every-minute
     * `bouncer:networks --requested` runs it instead.
     *
     * @return array<string, mixed>
     */
    protected function refresh(): array
    {
        if (! $this->cache->add(RefreshNetworks::LOCK, 1, RefreshNetworks::TTL)) {
            return ['error' => 'busy'];
        }

        $state = ['state' => 'running', 'at' => time()];
        $this->cache->put(RefreshNetworks::STATE, $state, RefreshNetworks::TTL);

        // Unwrapped as core does: Extend\Queue routing wraps the real driver.
        $driver = $this->queue instanceof RoutingQueue ? $this->queue->getDriver() : $this->queue;

        try {
            $driver instanceof SyncQueue
                ? $this->cache->put(RefreshNetworks::REQUESTED, 1, RefreshNetworks::TTL)
                : $this->queue->push(new RefreshNetworks());
        } catch (\Throwable $e) {
            // Nothing was queued: free the next try, then report as usual.
            $this->cache->forget(RefreshNetworks::LOCK);
            $this->cache->forget(RefreshNetworks::STATE);

            throw $e;
        }

        return $state;
    }

    /** @return array<string, mixed> */
    protected function map(Context $context): array
    {
        // Only the scheduler adds minutes up; this page says when it isn't keeping up.
        return $this->ledger->overview(self::days($context)) + [
            'stalled' => $this->ledger->backlog() > 5,
            'source' => $this->countries->available() ? $this->settings->get('map_source') : null,
            'enabled' => $this->settings->countryStats(),
            'monitor' => $this->settings->monitorOnly(),
            'server' => $this->cache->get(MapCommand::SERVER),
            'download' => $this->cache->get(MapCommand::STATE) ?? ['state' => 'idle'],
        ];
    }

    protected static function days(Context $context): int
    {
        // JSON:API allows no query parameters of our own, so these ride in filter[].
        $days = (int) ($context->request->getQueryParams()['filter']['days'] ?? 7);

        return in_array($days, [1, 7, 30], true) ? $days : 7;
    }

    /** @return array<string, array<string, mixed>> */
    protected function robotsCheck(): array
    {
        $base = $this->url->to('forum')->base();
        $options = [
            'timeout' => 5,
            'connect_timeout' => 3,
            'allow_redirects' => false,
            'http_errors' => false,
            'headers' => ['User-Agent' => 'ernestdefoe-bouncer robots check'],
        ];
        // Both at once, so the admin waits for one fetch, never two in a row.
        $results = Utils::settle([
            'robots' => $this->http->getAsync($base.'/robots.txt', $options),
            'ai' => $this->http->getAsync($base.'/ai.txt', $options),
        ])->wait();
        $out = [];

        foreach ($results as $key => $result) {
            $response = $result['value'] ?? null;
            // A failure is shown to the admin, who asked for this check.
            $out[$key] = $response instanceof ResponseInterface ? [
                'status' => $response->getStatusCode(),
                'bouncer' => $response->getHeaderLine('X-Bouncer') !== '',
                'body' => substr((string) $response->getBody(), 0, 20000),
            ] : ['status' => 0, 'bouncer' => false, 'body' => '', 'error' => $result['reason'] instanceof \Throwable ? $result['reason']->getMessage() : '?'];
        }

        return $out;
    }
}
