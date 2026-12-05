<?php
declare(strict_types=1);

/**
 * Composes and sends the enquiry notification.
 *
 * The authenticated sender is always the domain mailbox; the visitor's address
 * is used as Reply-To so replying from any mail client reaches the client.
 */
final class EnquiryNotifier
{
    private readonly SmtpTransport $transport;

    public function __construct(
        private readonly MailConfig $config,
        private readonly ?MailStore $store = null,
        ?SmtpTransport $transport = null,
    ) {
        $this->transport = $transport ?? new SmtpTransport($config);
    }

    /**
     * @return array{sent:bool, message_id:string, root_message_id_stored:bool, result:MailResult}
     */
    public function notify(int $contactId, string $name, string $email, string $projectType, string $message): array
    {
        $mail = new MailMessage(
            fromEmail: $this->config->fromEmail,
            fromName: $this->config->fromName,
            toEmail: $this->config->notifyEmail,
            subject: 'Portfolio enquiry: ' . $projectType,
            bodyText: self::buildBody($name, $email, $projectType, $message),
            replyTo: $email,
        );

        if (!$this->config->smtpReady()) {
            return [
                'sent' => false,
                'message_id' => $mail->messageId,
                'root_message_id_stored' => false,
                'result' => MailResult::failure('SMTP is not configured.'),
            ];
        }

        $result = $this->transport->send($mail);
        $rootStored = false;
        if ($result->ok && $this->store !== null && $contactId > 0) {
            try {
                $this->store->setRootMessageId($contactId, $mail->messageId);
                $rootStored = true;
            } catch (Throwable $exception) {
                // The mail was delivered; a missing migration or a failed
                // bookkeeping update must not report the notification as failed.
                error_log('Enquiry notification root Message-ID was not stored for enquiry ' . $contactId . ': ' . $exception->getMessage());
            }
        }

        return [
            'sent' => $result->ok,
            'message_id' => $mail->messageId,
            'root_message_id_stored' => $rootStored,
            'result' => $result,
        ];
    }

    public static function buildBody(string $name, string $email, string $projectType, string $message, ?DateTimeImmutable $receivedAt = null): string
    {
        $receivedAt ??= new DateTimeImmutable();

        return "New portfolio enquiry\n"
            . str_repeat('=', 24) . "\n\n"
            . 'Name: ' . $name . "\n"
            . 'Reply email: ' . $email . "\n"
            . 'Project type: ' . $projectType . "\n"
            . 'Received: ' . $receivedAt->format('Y-m-d H:i:s T') . "\n\n"
            . "Message:\n" . $message . "\n\n"
            . "Reply to this email to answer the client directly.\n";
    }
}
