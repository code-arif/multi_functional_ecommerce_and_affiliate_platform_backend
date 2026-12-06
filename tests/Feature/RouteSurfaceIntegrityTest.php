<?php

use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

/**
 * Laravel's RouteCollection keys routes by method + domain + URI and simply
 * overwrites on collision:
 *
 *     $this->routes[$method][$domainAndUri] = $route;
 *
 * The losing route therefore never appears in route:list, route:cache or
 * any other inspection — a second route file can silently shadow a whole
 * controller. This collection records every collision at registration time
 * so the guard below can fail on it.
 */
class DuplicateDetectingRouteCollection extends RouteCollection
{
    /** @var array<string, string> "METHOD uri" => first action */
    public array $registrations = [];

    /** @var array<string, array{0: string, 1: string}> "METHOD uri" => [shadowed, winner] */
    public array $duplicates = [];

    protected function addToCollections($route): void
    {
        $domainAndUri = $route->getDomain().$route->uri();
        $action = $route->getActionName();

        foreach ($route->methods() as $method) {
            // GET and HEAD are registered together as one route, not a collision.
            if ($method === 'HEAD') {
                continue;
            }

            $key = $method.' '.$domainAndUri;

            if (isset($this->registrations[$key])) {
                $this->duplicates[$key] = [$this->registrations[$key], $action];
            }

            $this->registrations[$key] = $action;
        }

        parent::addToCollections($route);
    }
}

it('registers every method and uri only once across route files', function () {
    $originalRouter = app('router');

    // A throw-away router with no registered routes, so the route files can
    // be replayed in isolation and every collision observed.
    $router = new Router(app('events'), app());
    $router->setRoutes($detector = new DuplicateDetectingRouteCollection);

    Route::swap($router);

    try {
        require base_path('routes/web.php');
        require base_path('routes/api.php');
    } finally {
        Route::swap($originalRouter);
    }

    $report = collect($detector->duplicates)
        ->map(fn (array $pair, string $key) => "{$key} → {$pair[0]} shadowed by {$pair[1]}")
        ->implode("\n");

    expect($detector->duplicates)->toBe(
        [],
        "Duplicate route registration detected (the shadowed action never serves):\n{$report}"
    );
});

/*
|--------------------------------------------------------------------------
| Route surface contract
|--------------------------------------------------------------------------
|
| The audited surface is 551 routes: 523 api routes, all under /api/v1, plus
| 28 web/framework routes. No route is namespaced `api.` (the retired
| duplicate mapper) and there are no seo/sitemap endpoints. These assertions
| make any addition or removal of a route a deliberate, reviewed change: when
| the surface is meant to move, bump the expected counts here and update
| docs/ROUTE_SURFACE_AUDIT.md in the same commit.
|
| The counts here are the ones the test environment sees. `route:list` in
| local development reports one extra route — `POST _boost/browser-logs`,
| registered by laravel/boost (a dev dependency) only outside APP_ENV=testing
| — which is why the total below is 557 and not the audited 558.
|
*/

it('keeps the audited route surface at 557 application routes', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->reject(fn ($route) => $route->uri() === '_boost/browser-logs')
        ->count();

    expect($routes)->toBe(
        557,
        'The registered route surface changed. If this addition or removal is intended, bump the '
        .'expected count here and update docs/ROUTE_SURFACE_AUDIT.md in the same commit.'
    );
});

it('keeps the audited api route surface at 530 routes', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))
        ->count();

    expect($routes)->toBe(
        530,
        'The /api surface changed. If this is intended, bump the expected count here and update '
        .'docs/ROUTE_SURFACE_AUDIT.md in the same commit.'
    );
});

it('serves every api route under the v1 prefix', function () {
    $offenders = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->filter(fn (string $uri) => str_starts_with($uri, 'api/') && ! str_starts_with($uri, 'api/v1/'))
        ->unique()
        ->sort()
        ->values()
        ->all();

    $this->assertSame(
        [],
        $offenders,
        "Routes served outside /api/v1 (module RouteServiceProviders must not map their own api prefix):\n"
        .implode("\n", $offenders)
    );
});

it('does not register api.-prefixed route names', function () {
    $offenders = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => (string) $route->getName())
        ->filter(fn (string $name) => str_starts_with($name, 'api.'))
        ->unique()
        ->sort()
        ->values()
        ->all();

    $this->assertSame(
        [],
        $offenders,
        "Route names still carry the retired duplicate mapper's prefix:\n".implode("\n", $offenders)
    );
});

it('exposes no seo or sitemap api routes', function () {
    $offenders = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_contains(strtolower($route->uri()), 'seo')
            || str_contains(strtolower($route->uri()), 'sitemap')
            || str_contains(strtolower((string) $route->getName()), 'seo'))
        ->map(fn ($route) => $route->uri().' ('.($route->getName() ?: 'unnamed').')')
        ->values()
        ->all();

    $this->assertSame(
        [],
        $offenders,
        'The five /api/v1/seo/* endpoints and /api/v1/sitemap.xml were removed in Part 3b-iii; '
        ."public/sitemap.xml is written by the scheduled sitemap:generate command:\n"
        .implode("\n", $offenders)
    );
});
