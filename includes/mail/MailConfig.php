<?php
declare(strict_types=1);

/**
 * Immutable mail configuration resolved from environment variables.
 *
 * Secrets are never echoed, logged or serialized. Readiness helpers let the
 * application degrade gracefully when the mailbox password has not been
 * supplied yet.
 */
final class MailConfig
{
    public function __construct(
        public readonly string $smtpHost = '',
        public readonly int $smtpPort = 465,
        public readonly string $smtpEncryption = 'ssl',
        public readonly string $smtpUser = '',
        #[\SensitiveParameter] public readonly string $smtpPassword = '',
        public readonly string $fromEmail = '',
        public readonly string $fromName = 'Kennedy Cheroben Portfolio',
        public readonly string $notifyEmail = '',
        public readonly string $imapHost = '',
        public readonly int $imapPort = 993,
        public readonly string $imapEncryption = 'ssl',
        public readonly string $imapUser = '',
        #[\SensitiveParameter] public readonly string $imapPassword = '',
        public readonly string $inboxFolder = 'INBOX',
        public readonly string $sentFolder = 'Sent',
        public readonly string $logFile = '',
        public readonly int $timeout = 20,
        public readonly bool $usePlusToken = false,
        public readonly int $maxMessagesPerRun = 250,
        public readonly bool $allowInsecureTransport = false,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $smtpPort = self::port(self::env('SMTP_PORT'), 465);
        $smtpEncryption = self::encryption(self::env('SMTP_ENCRYPTION'), $smtpPort);
        $smtpUser = self::clean(self::env('SMTP_USER', 'SMTP_USERNAME'));

        $imapPort = self::port(self::env('IMAP_PORT'), 993);
        $imapHost = self::clean(self::env('IMAP_HOST'));

        return new self(
            smtpHost: self::clean(self::env('SMTP_HOST')),
            smtpPort: $smtpPort,
            smtpEncryption: $smtpEncryption,
            smtpUser: $smtpUser,
            smtpPassword: self::secret('SMTP_PASS', 'SMTP_PASSWORD'),
            fromEmail: self::clean(self::env('SMTP_FROM', 'MAIL_FROM')) ?: $smtpUser,
            fromName: self::clean(self::env('MAIL_FROM_NAME')) ?: 'Kennedy Cheroben Portfolio',
            notifyEmail: self::clean(self::env('CONTACT_TO', 'MAIL_NOTIFY_TO')) ?: $smtpUser,
            imapHost: $imapHost !== '' ? $imapHost : self::clean(self::env('SMTP_HOST')),
            imapPort: $imapPort,
            imapEncryption: self::encryption(self::env('IMAP_ENCRYPTION'), $imapPort),
            imapUser: self::clean(self::env('IMAP_USER')) ?: $smtpUser,
            imapPassword: self::secret('IMAP_PASS', 'IMAP_PASSWORD'),
            inboxFolder: self::clean(self::env('MAIL_INBOX_FOLDER')) ?: 'INBOX',
            sentFolder: self::clean(self::env('MAIL_SENT_FOLDER')) ?: 'Sent',
            logFile: self::clean(self::env('MAIL_SYNC_LOG')) ?: dirname(__DIR__, 2) . '/storage/mail-sync.log',
            timeout: max(5, min(120, self::port(self::env('MAIL_TIMEOUT'), 20))),
            usePlusToken: self::env('MAIL_USE_PLUS_TOKEN') === '1',
            maxMessagesPerRun: max(1, min(2000, self::integer(self::env('MAIL_SYNC_BATCH'), 250))),
            allowInsecureTransport: self::env('MAIL_ALLOW_INSECURE_TRANSPORT') === '1',
        );
    }

    public function smtpReady(): bool
    {
        return $this->secureTransportAllowed($this->smtpEncryption)
            && $this->smtpHost !== ''
            && $this->smtpPort > 0
            && $this->smtpUser !== ''
            && $this->smtpPassword !== ''
            && $this->fromEmail !== ''
            && $this->notifyEmail !== ''
            && filter_var($this->fromEmail, FILTER_VALIDATE_EMAIL) !== false
            && filter_var($this->notifyEmail, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function imapReady(): bool
    {
        return $this->secureTransportAllowed($this->imapEncryption)
            && $this->imapHost !== ''
            && $this->imapPort > 0
            && $this->imapUser !== ''
            && $this->imapPassword !== ''
            && filter_var($this->imapUser, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Cleartext transport is denied unless the operator both opts in and runs
     * an explicitly non-production environment. A missing APP_ENV fails closed,
     * and the opt-in is ignored in production.
     */
    public function secureTransportAllowed(string $encryption): bool
    {
        if ($encryption !== 'none') {
            return true;
        }

        return $this->allowInsecureTransport && self::isExplicitLocalDevelopment();
    }

    private static function isExplicitLocalDevelopment(): bool
    {
        $environment = strtolower(trim((string) getenv('APP_ENV')));

        return in_array($environment, ['development', 'dev', 'local'], true);
    }

    /** Mailbox address used as the authenticated sender and default Reply-To. */
    public function mailboxAddress(): string
    {
        return $this->fromEmail !== '' ? $this->fromEmail : $this->smtpUser;
    }

    /**
     * Optional plus-addressed routing address, e.g.
     * contact+enq42.3f2a...@kennedycheroben.co.ke. Only used when explicitly
     * enabled because some servers reject unknown plus addresses.
     */
    public function plusAddress(int $contactId, string $threadToken): string
    {
        $mailbox = $this->mailboxAddress();
        $at = strrpos($mailbox, '@');
        if ($at === false || $contactId < 1 || !preg_match('/^[a-f0-9]{32}$/', $threadToken)) {
            return $mailbox;
        }

        return substr($mailbox, 0, $at) . '+enq' . $contactId . '.' . $threadToken . substr($mailbox, $at);
    }

    /** Safe diagnostics: never includes passwords. */
    public function redactedSummary(): array
    {
        return [
            'smtp' => [
                'host' => $this->smtpHost,
                'port' => $this->smtpPort,
                'encryption' => $this->smtpEncryption,
                'user' => $this->smtpUser,
                'password_set' => $this->smtpPassword !== '',
                'ready' => $this->smtpReady(),
            ],
            'imap' => [
                'host' => $this->imapHost,
                'port' => $this->imapPort,
                'encryption' => $this->imapEncryption,
                'user' => $this->imapUser,
                'password_set' => $this->imapPassword !== '',
                'ready' => $this->imapReady(),
                'inbox_folder' => $this->inboxFolder,
                'sent_folder' => $this->sentFolder,
            ],
            'log_file' => $this->logFile,
        ];
    }

    private static function env(string ...$keys): string
    {
        foreach ($keys as $key) {
            $value = getenv($key);
            if ($value !== false && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /** Passwords are not trimmed so a legitimate leading/trailing space survives. */
    private static function secret(string ...$keys): string
    {
        foreach ($keys as $key) {
            $value = getenv($key);
            if ($value !== false && (string) $value !== '') {
                return (string) $value;
            }
        }

        return '';
    }

    private static function clean(string $value): string
    {
        return (string) preg_replace('/[\r\n\0]+/', '', $value);
    }

    private static function port(string $value, int $default): int
    {
        $port = (int) $value;

        return $port > 0 && $port <= 65535 ? $port : $default;
    }

    private static function integer(string $value, int $default): int
    {
        $number = (int) $value;

        return $number > 0 ? $number : $default;
    }

    private static function encryption(string $value, int $port): string
    {
        $normalized = strtolower($value);
        if (in_array($normalized, ['ssl', 'tls', 'starttls', 'none'], true)) {
            return $normalized === 'starttls' ? 'tls' : $normalized;
        }

        return in_array($port, [465, 993], true) ? 'ssl' : ($port === 587 ? 'tls' : 'none');
    }
}
