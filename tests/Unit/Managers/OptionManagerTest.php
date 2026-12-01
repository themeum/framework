<?php

namespace Framework\Tests\Unit\Managers;

use Framework\Managers\OptionManager;
use Framework\Tests\Support\Database\TestWpdb;
use Framework\Tests\Unit\TestCase;

class OptionManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Prefixing goes through app()->prefix(), which needs a real Application.
        $this->bootstrap_application()->use_prefix('acme_');
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['framework_test_options'],
            $GLOBALS['framework_test_site_options'],
            $GLOBALS['framework_test_blog_id']
        );

        $cache = new \ReflectionProperty(OptionManager::class, 'cache');
        $cache->setAccessible(true);
        $cache->setValue(null, []);

        parent::tearDown();
    }

    public function test_set_site_then_get_site_returns_the_value_under_the_prefixed_name(): void
    {
        $manager = new OptionManager();

        $this->assertTrue($manager->set_site('license', ['key' => 'abc']));

        $this->assertSame(['key' => 'abc'], $manager->get_site('license'));
        $this->assertSame(['key' => 'abc'], $GLOBALS['framework_test_site_options']['acme_license']);
    }

    public function test_without_prefix_the_name_is_used_as_given(): void
    {
        $manager = new OptionManager();

        $manager->set_site('active_sitewide_plugins', ['kirki/kirki.php' => 1], false);

        $this->assertSame(['kirki/kirki.php' => 1], $manager->get_site('active_sitewide_plugins', null, false));
        $this->assertArrayHasKey('active_sitewide_plugins', $GLOBALS['framework_test_site_options']);
        $this->assertArrayNotHasKey('acme_active_sitewide_plugins', $GLOBALS['framework_test_site_options']);
    }

    public function test_get_site_returns_the_default_for_a_missing_option(): void
    {
        $manager = new OptionManager();

        $this->assertNull($manager->get_site('missing'));
        $this->assertSame('fallback', $manager->get_site('missing', 'fallback'));
    }

    public function test_delete_site_removes_the_option(): void
    {
        $manager = new OptionManager();
        $manager->set_site('license', 'abc');

        $this->assertTrue($manager->delete_site('license'));

        $this->assertSame('gone', $manager->get_site('license', 'gone'));
        $this->assertFalse($manager->delete_site('license'));
    }

    public function test_a_per_site_option_and_a_network_option_with_the_same_name_keep_their_own_values(): void
    {
        $manager = new OptionManager();

        $manager->set('mode', 'site-value');
        $manager->set_site('mode', 'network-value');

        $this->assertSame('site-value', $manager->get('mode'));
        $this->assertSame('network-value', $manager->get_site('mode'));

        $manager->delete_site('mode');

        $this->assertSame('site-value', $manager->get('mode'));
    }

    public function test_get_after_switching_site_does_not_return_the_previous_sites_cached_value(): void
    {
        global $wpdb;

        $manager = new OptionManager();

        $GLOBALS['framework_test_blog_id'] = 1;
        $manager->set('migrations', ['create_orders_table']);

        $GLOBALS['framework_test_blog_id'] = 2;
        $wpdb = new TestWpdb(['prefix' => 'wp_2_']);
        $wpdb->rows_affected = 0;

        $this->assertSame([], $manager->get('migrations', []));
        $this->assertStringContainsString('wp_2_options', end($wpdb->queries));
    }

    public function test_each_site_keeps_its_own_cached_value(): void
    {
        $manager = new OptionManager();

        $GLOBALS['framework_test_blog_id'] = 1;
        $manager->set('mode', 'site-1');

        $GLOBALS['framework_test_blog_id'] = 2;
        $manager->set('mode', 'site-2');
        $this->assertSame('site-2', $manager->get('mode'));

        $GLOBALS['framework_test_blog_id'] = 1;
        $this->assertSame('site-1', $manager->get('mode'));

        $manager->delete('mode');
        $GLOBALS['framework_test_blog_id'] = 2;
        $this->assertSame('site-2', $manager->get('mode'));
    }
}
