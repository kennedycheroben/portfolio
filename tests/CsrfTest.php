<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/includes/bootstrap.php';
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_POST['csrf_token'], $_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    public function testGeneratedTokenValidates(): void
    {
        $token = csrf_token();

        $this->assertSame(64, strlen($token));
        $this->assertTrue(csrf_valid($token));

        $_POST['csrf_token'] = $token;
        $this->assertTrue(csrf_valid());
    }

    public function testMissingAndMismatchedTokensAreRejected(): void
    {
        csrf_token();

        $this->assertFalse(csrf_valid(''));
        $this->assertFalse(csrf_valid('not-the-token'));
        $this->assertFalse(csrf_valid());

        $_POST['csrf_token'] = 'not-the-token';
        $this->assertFalse(csrf_valid());
    }

    public function testHeaderTokenIsAccepted(): void
    {
        $token = csrf_token();
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $token;

        $this->assertTrue(csrf_valid());
    }
}
