<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::prefix(config('solid.api.routing.prefix', 'solid'))->namespace('Fleetbase\Solid\Http\Controllers')->group(
    function ($router) {
        /*
        |--------------------------------------------------------------------------
        | Solid Extension API Routes
        |--------------------------------------------------------------------------
        |
        | Primary internal routes for console.
        */
        $router->prefix(config('solid.api.routing.internal_prefix', 'int'))->group(
            function ($router) {
                $router->group(
                    ['prefix' => 'v1'],
                    function ($router) {
                        $router->get('authenticate/{identifier}', 'SolidController@authenticate');
                        $router->group(['middleware' => ['fleetbase.protected']], function ($router) {
                            // Authentication status and management
                            $router->get('request-authentication', 'SolidController@requestAuthentication');
                            $router->get('authentication-status', 'SolidController@getAuthenticationStatus');
                            $router->post('logout', 'SolidController@logout');

                            // Pod browser: every location is a pod-relative `path`
                            $router->get('data', 'DataController@index');
                            $router->get('data/file', 'DataController@showFile');
                            $router->post('data/folder', 'DataController@createFolder');
                            $router->post('data/delete', 'DataController@delete');
                            $router->get('data/counts', 'DataController@counts');
                            $router->post('data/import', 'DataController@importResources');

                            // Server configuration
                            $router->get('server-config', 'SolidController@getServerConfig');
                            $router->post('server-config', 'SolidController@saveServerConfig');
                            $router->post('server-config/test', 'SolidController@testServerConfig');
                        });

                        $router->group(['prefix' => 'oidc'], function ($router) {
                            $router->any('complete-registration/{identifier}', 'OIDCController@completeRegistration');
                        });
                    }
                );
            }
        );
    }
);
