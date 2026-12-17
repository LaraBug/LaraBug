<?php

declare(strict_types=1);

namespace LaraBug\Tests;

use Exception;
use LaraBug\LaraBug;
use Illuminate\Http\Request;
use LaraBug\Tests\Mocks\LaraBugClient;
use PHPUnit\Framework\Attributes\Test;

/**
 * An exception report carries the request it happened in. The headers and
 * cookies that are somebody's login stay behind: a report is read by everyone
 * on the project, and a session cookie in it is that session.
 */
class ExceptionRedactionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('larabug.environments', ['testing']);
        $app['config']->set('larabug.sleep', 0);
        $app['config']->set('session.cookie', 'shop_session');
    }

    #[Test]
    public function the_headers_that_carry_a_login_or_a_key_are_redacted()
    {
        $headers = $this->reportFor(Request::create('/checkout', 'POST', server: [
            'HTTP_COOKIE' => 'shop_session=abc; theme=dark',
            'HTTP_X_API_KEY' => 'secret-key',
            'HTTP_PROXY_AUTHORIZATION' => 'Basic c2VjcmV0',
            'HTTP_X_CHECKOUT_STEP' => 'payment',
        ]))['HEADERS'];

        $this->assertSame('***', $headers['cookie']);
        $this->assertSame('***', $headers['x-api-key']);
        $this->assertSame('***', $headers['proxy-authorization']);
        $this->assertSame(['payment'], $headers['x-checkout-step']);
    }

    #[Test]
    public function the_session_and_remember_me_cookies_are_redacted_by_name()
    {
        $cookies = $this->reportFor(Request::create('/checkout', 'POST', cookies: [
            'shop_session' => 'session-id',
            'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d' => '1|token|hash',
            'theme' => 'dark',
        ]))['COOKIE'];

        $this->assertSame('***', $cookies['shop_session']);
        $this->assertSame('***', $cookies['remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d']);
        $this->assertSame('dark', $cookies['theme']);
    }

    #[Test]
    public function the_header_list_is_the_one_request_records_use()
    {
        config(['larabug.requests.redact_headers' => ['x-tenant']]);

        $headers = $this->reportFor(Request::create('/checkout', 'POST', server: [
            'HTTP_X_TENANT' => 'acme',
            'HTTP_X_CHECKOUT_STEP' => 'payment',
        ]))['HEADERS'];

        $this->assertSame('***', $headers['x-tenant']);
        $this->assertSame(['payment'], $headers['x-checkout-step']);
    }

    /**
     * @return array<string, mixed>
     */
    private function reportFor(Request $request): array
    {
        $this->app->instance('request', $request);

        $client = new LaraBugClient('login-key', 'project-key');

        (new LaraBug($client))->handle(new Exception('Checkout failed'));

        return $client->requests()[0]['exception']['storage'];
    }
}
