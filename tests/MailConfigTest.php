<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use MailConfig;
use PHPUnit\Framework\TestCase;

final class MailConfigTest extends TestCase
{
    /** @var list<string> */
    private array $touched = [];

    /** @var array<string, string|false> */
    private array $original = [];

    protected function tearDown(): void
    {
        foreach ($this->touched as $key) {
            $value = $this->original[$key] ?? false;
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
        $this->touched = [];
        $this->original = [];
    }

    private function remember(string $key): void
    {
        if (!array_key_exists($key, $this->original)) {
            $this->original[$key] = getenv($key);
        }
        if (!in_array($key, $this->touched, true)) {
            $this->touched[] = $key;
        }
    }

    private function setEnv(string $key, string $value): void
    {
        $this->remember($key);
        putenv($key . '=' . $value);
    }

    private function unsetEnv(string $key): void
    {
        $this->remember($key);
        putenv($key);
    }

    private function configureCleartextMailbox(): void
    {
        $this->setEnv('SMTP_HOST', 'mail.kennedycheroben.co.ke');
        $this->setEnv('SMTP_PORT', '25');
        $this->setEnv('SMTP_ENCRYPTION', 'none');
        $this->setEnv('SMTP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('SMTP_PASSWORD', 'fictional-password');
        $this->setEnv('CONTACT_TO', 'contact@kennedycheroben.co.ke');
        $this->setEnv('IMAP_HOST', 'mail.kennedycheroben.co.ke');
        $this->setEnv('IMAP_PORT', '143');
        $this->setEnv('IMAP_ENCRYPTION', 'none');
        $this->setEnv('IMAP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('IMAP_PASS', 'fictional-password');
    }

    public function testEnvironmentConfigurationAndReadiness(): void
    {
        $this->setEnv('SMTP_HOST', 'mail.kennedycheroben.co.ke');
        $this->setEnv('SMTP_PORT', '465');
        $this->setEnv('SMTP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('SMTP_PASSWORD', 'fictional-password');
        $this->setEnv('CONTACT_TO', 'contact@kennedycheroben.co.ke');
        $this->setEnv('IMAP_HOST', 'mail.kennedycheroben.co.ke');
        $this->setEnv('IMAP_PORT', '993');
        $this->setEnv('IMAP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('IMAP_PASS', 'fictional-password');
        $this->setEnv('MAIL_SENT_FOLDER', 'Sent Items');

        $config = MailConfig::fromEnvironment();

        $this->assertTrue($config->smtpReady());
        $this->assertTrue($config->imapReady());
        $this->assertSame('ssl', $config->smtpEncryption);
        $this->assertSame('ssl', $config->imapEncryption);
        $this->assertSame('Sent Items', $config->sentFolder);
        $this->assertSame('INBOX', $config->inboxFolder);
        $this->assertSame('contact@kennedycheroben.co.ke', $config->mailboxAddress());
    }

    public function testMissingPasswordMeansNotReady(): void
    {
        $this->setEnv('SMTP_HOST', 'mail.kennedycheroben.co.ke');
        $this->setEnv('SMTP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('SMTP_PASSWORD', '');
        $this->setEnv('IMAP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('IMAP_PASS', '');

        $config = MailConfig::fromEnvironment();

        $this->assertFalse($config->smtpReady());
        $this->assertFalse($config->imapReady());
    }

    public function testProductionRefusesCleartextSmtpAndImap(): void
    {
        $this->setEnv('APP_ENV', 'production');
        $this->unsetEnv('MAIL_ALLOW_INSECURE_TRANSPORT');
        $this->configureCleartextMailbox();

        $config = MailConfig::fromEnvironment();

        $this->assertSame('none', $config->smtpEncryption);
        $this->assertFalse($config->smtpReady());
        $this->assertFalse($config->imapReady());
    }

    public function testCleartextIsRejectedWhenAppEnvIsMissing(): void
    {
        $this->unsetEnv('APP_ENV');
        $this->setEnv('MAIL_ALLOW_INSECURE_TRANSPORT', '1');
        $this->configureCleartextMailbox();

        $config = MailConfig::fromEnvironment();

        $this->assertFalse($config->smtpReady());
        $this->assertFalse($config->imapReady());
    }

    public function testCleartextIsRejectedInProductionEvenWithTheDevelopmentOptIn(): void
    {
        $this->setEnv('APP_ENV', 'production');
        $this->setEnv('MAIL_ALLOW_INSECURE_TRANSPORT', '1');
        $this->configureCleartextMailbox();

        $config = MailConfig::fromEnvironment();

        $this->assertTrue($config->allowInsecureTransport);
        $this->assertFalse($config->smtpReady());
        $this->assertFalse($config->imapReady());
    }

    public function testExplicitLocalDevelopmentCanOptInToCleartext(): void
    {
        $this->setEnv('APP_ENV', 'development');
        $this->setEnv('MAIL_ALLOW_INSECURE_TRANSPORT', '1');
        $this->configureCleartextMailbox();

        $config = MailConfig::fromEnvironment();

        $this->assertTrue($config->smtpReady());
        $this->assertTrue($config->imapReady());
    }

    public function testExplicitLocalDevelopmentStillRequiresTheOptIn(): void
    {
        $this->setEnv('APP_ENV', 'development');
        $this->unsetEnv('MAIL_ALLOW_INSECURE_TRANSPORT');
        $this->configureCleartextMailbox();

        $config = MailConfig::fromEnvironment();

        $this->assertFalse($config->smtpReady());
        $this->assertFalse($config->imapReady());
    }

    public function testDefaultEncryptionForUnusualPortsAlsoFailsClosed(): void
    {
        $this->unsetEnv('APP_ENV');
        $this->unsetEnv('MAIL_ALLOW_INSECURE_TRANSPORT');
        $this->setEnv('SMTP_HOST', 'mail.kennedycheroben.co.ke');
        $this->setEnv('SMTP_PORT', '25');
        $this->setEnv('SMTP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('SMTP_PASSWORD', 'fictional-password');
        $this->setEnv('CONTACT_TO', 'contact@kennedycheroben.co.ke');
        $this->setEnv('IMAP_HOST', 'mail.kennedycheroben.co.ke');
        $this->setEnv('IMAP_PORT', '143');
        $this->setEnv('IMAP_USER', 'contact@kennedycheroben.co.ke');
        $this->setEnv('IMAP_PASS', 'fictional-password');

        $config = MailConfig::fromEnvironment();

        $this->assertSame('none', $config->smtpEncryption);
        $this->assertSame('none', $config->imapEncryption);
        $this->assertFalse($config->smtpReady());
        $this->assertFalse($config->imapReady());
    }

    public function testRedactedSummaryNeverContainsSecrets(): void
    {
        $this->setEnv('SMTP_PASSWORD', 'fictional-password-value');
        $this->setEnv('IMAP_PASS', 'another-fictional-secret');

        $config = MailConfig::fromEnvironment();
        $summary = $config->redactedSummary();
        $encoded = json_encode($summary);

        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('fictional-password-value', (string) $encoded);
        $this->assertStringNotContainsString('another-fictional-secret', (string) $encoded);
        $this->assertTrue($summary['smtp']['password_set']);
        $this->assertTrue($summary['imap']['password_set']);
    }

    public function testPlusAddressFormatWhenEnabled(): void
    {
        $config = \portfolio_test_config(['usePlusToken' => true]);
        $address = $config->plusAddress(12, str_repeat('a', 32));

        $this->assertSame('contact+enq12.' . str_repeat('a', 32) . '@kennedycheroben.co.ke', $address);
    }

    public function testPlusAddressRejectsInvalidToken(): void
    {
        $config = \portfolio_test_config(['usePlusToken' => true]);

        $this->assertSame('contact@kennedycheroben.co.ke', $config->plusAddress(12, 'short'));
    }

    public function testHeaderValuesAreStrippedOfNewlines(): void
    {
        $this->setEnv('MAIL_FROM_NAME', "Portfolio\r\nBcc: attacker@example.com");

        $config = MailConfig::fromEnvironment();

        $this->assertSame('PortfolioBcc: attacker@example.com', $config->fromName);
        $this->assertStringNotContainsString("\r", $config->fromName);
        $this->assertStringNotContainsString("\n", $config->fromName);
    }
}
