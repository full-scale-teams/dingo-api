<?php

namespace Dingo\Api\Tests\Stubs;

use Dingo\Api\Routing\Router;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;

class ConsoleRouteServiceProviderStub extends RouteServiceProvider
{
    public function boot()
    {
        $this->routes(function () {
            $this->app['router']->get('web/page', function () {
                return 'web page';
            })->name('web.page');

            $api = $this->app[Router::class];

            $api->version('v1', function ($api) {
                $api->get('users', ['as' => 'users.index', 'uses' => RoutingControllerStub::class.'@index']);
                $api->get('closure/{id}', ['as' => 'closure.show', 'uses' => function ($id) {
                    return ['id' => $id];
                }]);
            });

            $api->version('v2', ['middleware' => 'api.auth', 'scopes' => ['read_things']], function ($api) {
                $api->post('things', ['as' => 'things.store', 'uses' => RoutingControllerOtherStub::class.'@find']);
            });
        });
    }
}
