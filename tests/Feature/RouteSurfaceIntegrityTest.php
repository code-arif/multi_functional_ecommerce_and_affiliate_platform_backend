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
