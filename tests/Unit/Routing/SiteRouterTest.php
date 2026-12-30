<?php

namespace Framework\Tests\Unit\Routing;

use Framework\Contracts\Middleware;
use Framework\Contracts\Request as RequestContract;
use Framework\Http\Request;
use Framework\Managers\CookieManager;
use Framework\Managers\LogManager;
use Framework\Managers\SessionManager;
use Framework\Route;
use Framework\Routing\SiteRouter;
use Framework\Tests\Support\Http\RecordingCookieManager;
use Framework\Tests\Support\Queue\RecordingLogger;
use Framework\Tests\Support\Session\RecordingSessionHandler;
use Framework\Tests\Support\Session\TestSessionManager;
use Framework\Tests\Unit\TestCase;
use Framework\Wordpress\Constants\HookNames;

use function Framework\app;

class SiteRouterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->reset_route_state();
        Route::set_namespace('framework/v1');
        Route::set_site_namespace('framework');
        $this->bootstrap_application();
    }

    public function test_site_block_marks_routes_as_site_routes(): void
    {
        Route::site(function () {
            Route::get('shop/{id:int}', [SiteRouterTestController::class, 'show'])
                ->name('shop.show');
        });

        $routes = Route::get_site_routes();

        $this->assertCount(1, $routes);
        $this->assertTrue($routes[0]->is_site_route());
        $this->assertSame('shop/{id:int}', $routes[0]->get_endpoint());
        $this->assertSame('shop.show', $routes[0]->get_name());
        $this->assertSame(['id' => 'int'], $routes[0]->get_param_types());
    }

    public function test_fluent_site_marker_and_group_prefix(): void
    {
        Route::group(['prefix' => 'shop'], function () {
            Route::get('products/{id}', [SiteRouterTestController::class, 'show'])
                ->as_site()
                ->where('id', 'int')
                ->name('products.show');
        });

        $route = Route::get_site_routes()[0];

        $this->assertTrue($route->is_site_route());
        $this->assertSame('shop/products/{id}', $route->get_endpoint());
        $this->assertSame(Route::find_named_route('products.show'), $route);
    }

    public function test_register_skips_site_routes(): void
    {
        Route::get('api/ping', [SiteRouterTestController::class, 'show']);
        Route::get('page', [SiteRouterTestController::class, 'show'])->as_site();

        $rest = array_values(array_filter(Route::get_routes(), function (Route $route) {
            return !$route->is_site_route();
        }));
        $site = Route::get_site_routes();

        $this->assertCount(1, $rest);
        $this->assertCount(1, $site);

        $site[0]->register();
        $this->assertTrue($site[0]->is_site_route());
    }

    public function test_dispatch_site_injects_request_and_runs_middleware(): void
    {
        SiteRouterTestMiddleware::$called = false;

        Route::site(function () {
            Route::get('hello', [SiteRouterTestController::class, 'show'])
                ->middleware([SiteRouterTestMiddleware::class]);
        });

        $route = Route::get_site_routes()[0];
        $result = $route->dispatch_site(['id' => 10]);

        $this->assertTrue(SiteRouterTestMiddleware::$called);
        $this->assertInstanceOf(Request::class, $result);
        $this->assertSame(10, $result->route('id'));
    }

    public function test_dispatch_site_supports_closures(): void
    {
        Route::site(function () {
            Route::get('hello', function (Request $request) {
                return 'hi-' . $request->route('name');
            });
        });

        $result = Route::get_site_routes()[0]->dispatch_site(['name' => 'sajeeb']);

        $this->assertSame('hi-sajeeb', $result);
    }

    public function test_dispatch_site_injects_closure_route_params(): void
    {
        Route::site(function () {
            Route::get('hello/{name:alpha}', function (Request $request, string $name) {
                return 'hi-' . $name;
            })->name('hello');
        });

        $result = Route::get_site_routes()[0]->dispatch_site(['name' => 'sajeeb']);

        $this->assertSame('hi-sajeeb', $result);
    }

    public function test_template_hook_aliases_set_hook_name(): void
    {
        Route::site(function () {
            Route::get('dashboard', [SiteRouterTestController::class, 'show'])
                ->template_redirect()
                ->name('dashboard');

            Route::get('legacy', [SiteRouterTestController::class, 'show'])
                ->template_include(20)
                ->name('legacy');
        });

        $routes = Route::get_site_routes();

        $this->assertSame(HookNames::TEMPLATE_REDIRECT, $routes[0]->get_hook_name());
        $this->assertSame(10, $routes[0]->get_hook_priority());
        $this->assertSame(HookNames::TEMPLATE_INCLUDE, $routes[1]->get_hook_name());
        $this->assertSame(20, $routes[1]->get_hook_priority());
    }

    public function test_default_hook_is_template_include(): void
    {
        Route::site(function () {
            Route::get('shop', [SiteRouterTestController::class, 'show'])
                ->name('shop');
        });

        $route = Route::get_site_routes()[0];

        $this->assertSame(HookNames::TEMPLATE_INCLUDE, $route->get_hook_name());
    }

    public function test_handle_template_include_registers_view_context(): void
    {
        $views = sys_get_temp_dir() . '/framework-site-views-' . uniqid();
        mkdir($views, 0777, true);
        file_put_contents(
            $views . '/product.php',
            '<?php echo esc_html((string) \Framework\view_data("title", ""));'
        );

        $app = $this->bootstrap_application();
        $app->use_view_path($views);
        $app->instance(\Framework\View\TemplateEngine::class, new \Framework\View\TemplateEngine());
        $app->instance(\Framework\View\ViewContext::class, new \Framework\View\ViewContext());

        Route::site(function () {
            Route::get('shop/product', function (Request $request) {
                return \Framework\view('product', ['title' => 'Widget'])->partial();
            })->name('shop.product');
        });

        $router = new SiteRouter('framework');
        $router->boot(Route::get_site_routes());

        $reflection = new \ReflectionClass($router);
        $route_id_method = $reflection->getMethod('route_id');
        $route_id_method->setAccessible(true);
        $route_id = $route_id_method->invoke($router, Route::get_site_routes()[0]);

        $GLOBALS['framework_test_query_vars'] = [
            'framework_route' => $route_id,
        ];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $resolved = $router->handle_template_include('/theme/index.php', 10);

        $this->assertSame(realpath($views . '/product.php'), $resolved);

        ob_start();
        require $resolved;
        $output = (string) ob_get_clean();

        $this->assertSame('Widget', $output);

        unset($GLOBALS['framework_test_query_vars'], $_SERVER['REQUEST_METHOD']);
        app(\Framework\View\ViewContext::class)->clear();

        $files = scandir($views);
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            unlink($views . '/' . $file);
        }
        rmdir($views);
    }

    public function test_handle_template_include_returns_layout_wrapper_when_layout_enabled(): void
    {
        $views = sys_get_temp_dir() . '/framework-site-views-' . uniqid();
        mkdir($views, 0777, true);
        file_put_contents(
            $views . '/product.php',
            '<?php echo esc_html((string) \Framework\view_data("title", ""));'
        );

        $app = $this->bootstrap_application();
        $app->use_view_path($views);
        $app->instance(\Framework\View\TemplateEngine::class, new \Framework\View\TemplateEngine());
        $app->instance(\Framework\View\ViewContext::class, new \Framework\View\ViewContext());

        Route::site(function () {
            Route::get('shop/product', function (Request $request) {
                return \Framework\view('product', ['title' => 'Widget']);
            })->name('shop.product');
        });

        $router = new SiteRouter('framework');
        $router->boot(Route::get_site_routes());

        $reflection = new \ReflectionClass($router);
        $route_id_method = $reflection->getMethod('route_id');
        $route_id_method->setAccessible(true);
        $route_id = $route_id_method->invoke($router, Route::get_site_routes()[0]);

        $GLOBALS['framework_test_query_vars'] = [
            'framework_route' => $route_id,
        ];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $resolved = $router->handle_template_include('/theme/index.php', 10);
        $wrapper = app(\Framework\View\TemplateEngine::class)->layout_wrapper_path();

        $this->assertSame(realpath($wrapper) ?: $wrapper, realpath($resolved) ?: $resolved);

        ob_start();
        require $resolved;
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('<!--header-->', $output);
        $this->assertStringContainsString('Widget', $output);
        $this->assertStringContainsString('<!--footer-->', $output);

        unset($GLOBALS['framework_test_query_vars'], $_SERVER['REQUEST_METHOD']);
        app(\Framework\View\ViewContext::class)->clear();

        $files = scandir($views);
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            unlink($views . '/' . $file);
        }
        rmdir($views);
    }

    public function test_site_url_builds_named_path(): void
    {
        Route::site(function () {
            Route::get('shop/products/{id}', [SiteRouterTestController::class, 'show'])
                ->name('products.show');
        });

        $router = new SiteRouter('framework');
        $router->boot(Route::get_site_routes());
        Route::set_site_router($router);

        $url = Route::site_url('products.show', ['id' => 42]);

        $this->assertStringContainsString('shop/products/42', $url);
    }

    public function test_a_template_include_route_saves_the_session_before_the_template_renders(): void
    {
        $views = sys_get_temp_dir() . '/framework-site-views-' . uniqid();
        mkdir($views, 0777, true);
        file_put_contents(
            $views . '/shop.php',
            '<?php echo esc_html((string) \Framework\view_data("title", ""));'
        );

        $app = $this->bootstrap_application();
        $app->use_view_path($views);
        $app->instance(\Framework\View\TemplateEngine::class, new \Framework\View\TemplateEngine());
        $app->instance(\Framework\View\ViewContext::class, new \Framework\View\ViewContext());

        $handler = new RecordingSessionHandler();
        $cookies = new RecordingCookieManager();
        $cookies->set_default_path_and_domain('/', null, false, 'Lax');
        $session = new TestSessionManager($handler);

        $app->instance(CookieManager::class, $cookies);
        $app->instance(SessionManager::class, $session);
        $app->instance('session', $session);

        Route::site(function () {
            Route::get('shop', function (Request $request) {
                \Framework\session()->put('data', ['name' => 'John Doe']);

                return \Framework\view('shop', ['title' => 'Shop'])->layout(false);
            })->name('shop')->match_page();
        });

        $router = new SiteRouter('framework');
        $router->boot(Route::get_site_routes());

        $reflection = new \ReflectionClass($router);
        $route_id_method = $reflection->getMethod('route_id');
        $route_id_method->setAccessible(true);
        $route_id = $route_id_method->invoke($router, Route::get_site_routes()[0]);

        // The route matches an existing WordPress page, exactly as ->match_page() means.
        $GLOBALS['framework_test_query_vars'] = ['framework_route' => $route_id];
        $GLOBALS['framework_test_is_page'] = true;
        $GLOBALS['framework_test_pages'] = ['shop' => 12];
        $GLOBALS['framework_test_queried_object_id'] = 12;
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $router->handle_template_include('/theme/index.php', 10);

        // WordPress includes the returned template next, which begins output. By
        // then the payload must already be stored and the id cookie emitted.
        $this->assertCount(1, $handler->writes, 'The session was never written on the template_include path.');
        $this->assertSame(
            ['name' => 'John Doe'],
            $handler->last_written_payload()['data']
        );
        $this->assertContains($session->get_name(), $cookies->sent_names());
        $this->assertSame([], $cookies->get_queued_cookies());
        $this->assertSame([], $session->warnings);

        unset(
            $GLOBALS['framework_test_query_vars'],
            $GLOBALS['framework_test_is_page'],
            $GLOBALS['framework_test_pages'],
            $GLOBALS['framework_test_queried_object_id'],
            $_SERVER['REQUEST_METHOD']
        );
        app(\Framework\View\ViewContext::class)->clear();

        unlink($views . '/shop.php');
        rmdir($views);
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['framework_test_query_vars'],
            $GLOBALS['framework_test_status_header'],
            $GLOBALS['wp'],
            $_SERVER['REQUEST_METHOD']
        );

        parent::tearDown();
    }

    protected function boot_router(string $routing_method = Route::ROUTING_PARSE_REQUEST): SiteRouter
    {
        $router = new SiteRouter('framework', $routing_method);
        $router->boot(Route::get_site_routes());

        return $router;
    }

    protected function route_id(SiteRouter $router, Route $route): string
    {
        $method = (new \ReflectionClass($router))->getMethod('route_id');
        $method->setAccessible(true);

        return $method->invoke($router, $route);
    }

    protected function make_wp(string $request): \stdClass
    {
        $wp = new \stdClass();
        $wp->request = $request;
        $wp->query_vars = ['pagename' => $request];

        return $wp;
    }

    protected function has_redirect_canonical_override(): bool
    {
        foreach ($GLOBALS['framework_test_filters']['redirect_canonical'] ?? [] as $callbacks) {
            foreach ($callbacks as [$callback]) {
                if ($callback === '__return_false') {
                    return true;
                }
            }
        }

        return false;
    }

    public function test_parse_request_without_condition_sets_route_query_vars(): void
    {
        Route::site(function () {
            Route::get('brands/{slug}', [SiteRouterTestController::class, 'show'])->name('brands');
        });

        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);

        $id = $this->route_id($router, Route::get_site_routes()[0]);
        $this->assertSame(['framework_route' => $id, 'framework_p_slug' => 'arden'], $wp->query_vars);
        $this->assertTrue($this->has_redirect_canonical_override());
    }

    public function test_parse_request_truthy_condition_matches_like_no_condition(): void
    {
        Route::site(function () {
            Route::get('brands/{slug}', [SiteRouterTestController::class, 'show'])
                ->when(function () {
                    return 1;
                })
                ->name('brands');
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);

        $id = $this->route_id($router, Route::get_site_routes()[0]);
        $this->assertSame(['framework_route' => $id, 'framework_p_slug' => 'arden'], $wp->query_vars);
        $this->assertTrue($this->has_redirect_canonical_override());
    }

    public function test_parse_request_falsy_condition_leaves_wordpress_query_alone(): void
    {
        Route::site(function () {
            Route::get('brands/{slug}', [SiteRouterTestController::class, 'show'])
                ->when(function () {
                    return false;
                });
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);

        $this->assertSame(['pagename' => 'brands/arden'], $wp->query_vars);
        $this->assertFalse($this->has_redirect_canonical_override());
    }

    public function test_parse_request_declined_route_falls_through_to_the_next_match(): void
    {
        Route::site(function () {
            Route::get('brands/{slug}', [SiteRouterTestController::class, 'show'])
                ->when(function () {
                    return false;
                });
            Route::get('{section}/{slug}', [SiteRouterTestController::class, 'show']);
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);

        $id = $this->route_id($router, Route::get_site_routes()[1]);
        $this->assertSame($id, $wp->query_vars['framework_route']);
        $this->assertSame('brands', $wp->query_vars['framework_p_section']);
    }

    public function test_parse_request_condition_receives_named_params_and_untouched_wp(): void
    {
        $received = [];

        Route::site(function () use (&$received) {
            Route::get('brands/{listing_slug}', [SiteRouterTestController::class, 'show'])
                ->when(function (array $params, $wp) use (&$received) {
                    $received = [$params, $wp, $wp->query_vars];

                    return true;
                });
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);

        $this->assertSame(['listing_slug' => 'arden'], $received[0]);
        $this->assertSame($wp, $received[1]);
        $this->assertSame(['pagename' => 'brands/arden'], $received[2]);
    }

    public function test_parse_request_condition_is_not_called_when_the_pattern_misses(): void
    {
        $calls = 0;

        Route::site(function () use (&$calls) {
            Route::get('brands/{slug}', [SiteRouterTestController::class, 'show'])
                ->when(function () use (&$calls) {
                    $calls++;

                    return true;
                });
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $router->intercept_parse_request($this->make_wp('about'));

        $this->assertSame(0, $calls);
    }

    public function test_parse_request_condition_skips_routes_for_another_method(): void
    {
        $calls = 0;

        Route::site(function () use (&$calls) {
            Route::post('brands/{slug}', [SiteRouterTestController::class, 'show'])
                ->when(function () use (&$calls) {
                    $calls++;

                    return true;
                });
            Route::get('brands/{slug}', [SiteRouterTestController::class, 'show']);
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);

        $this->assertSame(0, $calls);
        $this->assertSame(
            $this->route_id($router, Route::get_site_routes()[1]),
            $wp->query_vars['framework_route']
        );
    }

    public function test_parse_request_calls_the_condition_once_per_request(): void
    {
        $calls = 0;

        Route::site(function () use (&$calls) {
            Route::get('brands/{slug}', function (Request $request) {
                return __FILE__;
            })->when(function () use (&$calls) {
                $calls++;

                return true;
            });
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);
        $GLOBALS['framework_test_query_vars'] = $wp->query_vars;

        $this->assertSame(__FILE__, $router->handle_template_include('/theme/index.php', 10));
        $this->assertSame(1, $calls);
    }

    public function test_rewrite_rules_falsy_condition_gives_a_404(): void
    {
        $received = [];

        Route::site(function () use (&$received) {
            Route::get('brands/{slug}', function (Request $request) {
                return __FILE__;
            })->when(function (array $params, $wp) use (&$received) {
                $received = [$params, $wp];

                return false;
            });
        });

        app()->instance(LogManager::class, new RecordingLogger());
        $router = $this->boot_router(Route::ROUTING_REWRITE_RULES);
        $GLOBALS['wp'] = $this->make_wp('brands/arden');
        $GLOBALS['framework_test_query_vars'] = [
            'framework_route' => $this->route_id($router, Route::get_site_routes()[0]),
            'framework_p_slug' => 'arden',
        ];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        try {
            $router->handle_template_include('/theme/index.php', 10);
            $this->fail('A declined route must not dispatch.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Not Found', $exception->getMessage());
        }

        $this->assertSame(404, $GLOBALS['framework_test_status_header']);
        $this->assertSame(['slug' => 'arden'], $received[0]);
        $this->assertSame($GLOBALS['wp'], $received[1]);
    }

    public function test_parse_request_decline_also_skips_other_method_routes_on_the_same_path(): void
    {
        Route::site(function () {
            Route::get('brands/{slug}', [SiteRouterTestController::class, 'show'])
                ->when(function () {
                    return false;
                });
            Route::post('brands/{slug}', [SiteRouterTestController::class, 'show']);
            Route::get('{section}/{slug}', [SiteRouterTestController::class, 'show']);
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $router = $this->boot_router();
        $wp = $this->make_wp('brands/arden');
        $router->intercept_parse_request($wp);

        $this->assertSame(
            $this->route_id($router, Route::get_site_routes()[2]),
            $wp->query_vars['framework_route']
        );
    }

    public function test_when_replaces_an_earlier_condition(): void
    {
        $first = function () {
            return false;
        };
        $second = function () {
            return true;
        };

        $route = Route::get('brands/{slug}', [SiteRouterTestController::class, 'show']);

        $this->assertSame($route, $route->when($first));
        $route->when($second);

        $this->assertSame($second, $route->get_condition());
    }
}

class SiteRouterTestController
{
    public function show(RequestContract $request)
    {
        return $request;
    }
}

class SiteRouterTestMiddleware implements Middleware
{
    /**
     * @var bool
     */
    public static $called = false;

    public function handle(RequestContract $request, callable $next)
    {
        static::$called = true;

        return $next($request);
    }
}
