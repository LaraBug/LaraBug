<?php

namespace LaraBug\Tests;

use LaraBug\LaraBug;
use RuntimeException;
use Illuminate\Support\Facades\Auth;
use LaraBug\Tests\Mocks\LaraBugClient;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Foundation\Auth\User as AuthUser;

class UserTest extends TestCase
{
    protected LaraBugClient $client;

    protected LaraBug $laraBug;

    public function setUp(): void
    {
        parent::setUp();

        $this->laraBug = new LaraBug($this->client = new LaraBugClient(
            'login_key',
            'project_key'
        ));
    }

    #[Test]
    public function it_return_custom_user()
    {
        $this->actingAs((new CustomerUser())->forceFill([
            'id' => 1,
            'username' => 'username',
            'password' => 'password',
            'email' => 'email',
        ]));

        $this->assertSame(['id' => 1, 'username' => 'username', 'password' => 'password', 'email' => 'email'], $this->laraBug->getUser());
    }

    #[Test]
    public function it_return_custom_user_with_to_larabug()
    {
        $this->actingAs((new CustomerUserWithToLarabug())->forceFill([
            'id' => 1,
            'username' => 'username',
            'password' => 'password',
            'email' => 'email',
        ]));

        $this->assertSame(['username' => 'username', 'email' => 'email'], $this->laraBug->getUser());
    }

    #[Test]
    public function it_returns_nothing_for_ghost()
    {
        $this->assertSame(null, $this->laraBug->getUser());
    }

    #[Test]
    public function an_exception_is_still_reported_when_its_user_cannot_be_resolved()
    {
        config(['larabug.environments' => ['testing'], 'larabug.sleep' => 0]);

        // A "remember me" cookie resolves the user with a query, against a
        // database that is often the reason for the exception.
        Auth::shouldReceive('user')->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] Connection refused'));

        $this->laraBug->handle(new RuntimeException('Database is down'));

        $this->client->assertRequestsSent(1);
        $this->assertNull($this->client->requests()[0]['user']);
    }
}

class CustomerUser extends AuthUser
{
    protected $guarded = [];
}

class CustomerUserWithToLarabug extends CustomerUser implements \LaraBug\Concerns\Larabugable
{
    public function toLarabug()
    {
        return [
            'username' => $this->username,
            'email' => $this->email,
        ];
    }
}
