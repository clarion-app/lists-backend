<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every route of the package, read from the router rather than from a list
 * written here, answers 401 to an unauthenticated JSON request and writes
 * nothing.
 *
 * The router also holds GET lists/create and GET lists/{list}/edit, which the
 * resource registration adds without controller methods. They are kept as
 * they are and covered here like every other route.
 */
class AuthTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    /** The routes the package must have, as "METHOD uri" with the uri relative to the prefix. */
    private const REQUIRED = [
        'GET lists',
        'POST lists',
        'GET lists/{list}',
        'PUT lists/{list}',
        'PATCH lists/{list}',
        'DELETE lists/{list}',
        'POST lists/{id}/clone',
        'POST lists/{list_id}/items',
        'PATCH lists/{list_id}/items/{item_id}',
        'DELETE lists/{list_id}/items/{item_id}',
        'POST lists/{list_id}/items/{item_id}/move',
        'POST lists/{list_id}/items/{item_id}/check',
        'POST lists/{list_id}/items/{item_id}/uncheck',
        'POST lists/{list_id}/uncheck-all',
    ];

    private function prefix(): string
    {
        return ltrim(self::PREFIX, '/').'/';
    }

    /** @return list<array{method: string, uri: string}> every method of every package route */
    private function packageRoutes(): array
    {
        $found = [];
        /** @var RoutingRoute $route */
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (!str_starts_with($route->uri(), $this->prefix())) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $found[] = ['method' => $method, 'uri' => $route->uri()];
            }
        }

        return $found;
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    #[Test]
    public function the_router_holds_every_required_route(): void
    {
        $prefix = $this->prefix();
        $present = array_map(
            fn (array $r) => $r['method'].' '.substr($r['uri'], strlen($prefix)),
            $this->packageRoutes()
        );

        foreach (self::REQUIRED as $required) {
            $this->assertContains($required, $present, "the package has no route {$required}");
        }
    }

    #[Test]
    public function every_package_route_answers_401_unauthenticated_and_writes_nothing(): void
    {
        // Rows a write could touch, created as a signed-in person, then signed out.
        $this->signIn();
        $created = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [['name' => 'Milk']]]);
        $created->assertStatus(201);
        $listId = (string) $created->json('id');
        $itemId = (string) $created->json('items.0.id');
        $this->app['auth']->guard('api')->logout();
        $this->app['auth']->forgetGuards();

        $routes = $this->packageRoutes();
        $this->assertNotEmpty($routes, 'premise: the package registers routes');
        $before = $this->snapshot();

        foreach ($routes as ['method' => $method, 'uri' => $uri]) {
            $url = '/'.preg_replace(
                ['/\{list_id\}/', '/\{item_id\}/', '/\{list\}/', '/\{id\}/'],
                [$listId, $itemId, $listId, $listId],
                $uri
            );
            $this->assertStringNotContainsString('{', $url, "every parameter of {$uri} is filled in");

            $response = $this->json($method, $url, ['name' => 'Changed', 'items' => [['name' => 'Changed']]]);

            $this->assertSame(401, $response->getStatusCode(), "{$method} {$uri} answers 401 unauthenticated");
            $this->assertSame($before, $this->snapshot(), "{$method} {$uri} wrote nothing");
        }
    }
}
