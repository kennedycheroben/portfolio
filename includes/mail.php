<?php
declare(strict_types=1);

/**
 * Small mail subsystem used by the contact form, the admin conversation view
 * and the cron synchronization job. No Composer dependency and no PHP IMAP
 * extension requirement.
 */
require_once __DIR__ . '/mail/MailException.php';
require_once __DIR__ . '/mail/MailConfig.php';
require_once __DIR__ . '/mail/MailResult.php';
require_once __DIR__ . '/mail/MailMessage.php';
require_once __DIR__ . '/mail/MailView.php';
require_once __DIR__ . '/mail/MailSocket.php';
require_once __DIR__ . '/mail/StreamMailSocket.php';
require_once __DIR__ . '/mail/SmtpTransport.php';
require_once __DIR__ . '/mail/ImapMailbox.php';
require_once __DIR__ . '/mail/ImapClient.php';
require_once __DIR__ . '/mail/MessageParser.php';
require_once __DIR__ . '/mail/MimeParser.php';
require_once __DIR__ . '/mail/MailStore.php';
require_once __DIR__ . '/mail/MailSync.php';
require_once __DIR__ . '/mail/EnquiryNotifier.php';
