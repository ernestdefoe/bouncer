<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

namespace ErnestDefoe\Bouncer\Http;

use ErnestDefoe\Bouncer\ClientIp;
use ErnestDefoe\Bouncer\Geo\Recorder;
use Flarum\Http\RequestUtil;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Counts scanner probes (/wp-login.php, /.env…) for the map. They have no
 * route, so they never reach Guard, which runs after routing: this runs
 * before it, and only looks at the path. The request goes on unchanged.
 */
class ProbeCounter implements MiddlewareInterface
{
    public function __construct(
        protected ClientIp $clientIp,
        protected Recorder $recorder,
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if (Recorder::probe(Guard::path($request)) && RequestUtil::getActor($request)->isGuest()) {
            $ip = $this->clientIp->resolve($request);

            if (ClientIp::isPublic($ip)) {
                $this->recorder->record($ip, 'Z', null, $this->clientIp->viaCloudflare ? strtoupper($request->getHeaderLine('CF-IPCountry')) : null);
            }
        }

        return $handler->handle($request);
    }
}
