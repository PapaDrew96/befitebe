<?php

declare(strict_types=1);

namespace Befit\Service;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

final class MailService
{
    public function __construct(
        private readonly bool $enabled,
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption,
        private readonly string $username,
        private readonly string $password,
        private readonly string $from,
        private readonly string $fromName
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function sendText(
        string $to,
        string $subject,
        string $body
    ): bool {
        return $this->send(
            $to,
            $subject,
            $body,
            null
        );
    }

    public function sendHtml(
        string $to,
        string $subject,
        string $html,
        string $text = '',
        array $cc = []
    ): bool {
        return $this->send(
            $to,
            $subject,
            $html,
            $text,
            $cc
        );
    }

    private function send(
        string $to,
        string $subject,
        string $body,
        ?string $plainText,
        array $cc = []
    ): bool {
        if (
            !$this->enabled ||
            trim($to) === ''
        ) {
            return false;
        }

        $mail = new PHPMailer(true);

        try {
            $mail->isSMTP();

            $mail->Host = $this->host;
            $mail->Port = $this->port;
            $mail->SMTPAuth = true;
            $mail->Username = $this->username;
            $mail->Password = $this->password;

            $mail->CharSet = 'UTF-8';
            $mail->Encoding = 'base64';
            $mail->Timeout = 20;

            $encryption = strtolower(
                trim($this->encryption)
            );

            if (
                $encryption === 'ssl' ||
                $encryption === 'smtps'
            ) {
                $mail->SMTPSecure =
                    PHPMailer::ENCRYPTION_SMTPS;

            } elseif (
                $encryption === 'tls' ||
                $encryption === 'starttls'
            ) {
                $mail->SMTPSecure =
                    PHPMailer::ENCRYPTION_STARTTLS;

            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            $mail->setFrom(
                $this->from,
                $this->fromName
            );

            $mail->addAddress($to);

            foreach ($cc as $ccEmail) {
                $mail->addCC($ccEmail);
            }

            $mail->Subject = $subject;

            if ($plainText !== null) {
                $mail->isHTML(true);
                $mail->Body = $body;
                $mail->AltBody = $plainText;
            } else {
                $mail->isHTML(false);
                $mail->Body = $body;
            }

            return $mail->send();

        } catch (Exception $exception) {
            error_log(
                'BE-FIT mail delivery failed: ' .
                $exception->getMessage()
            );

            return false;
        }
    }
}