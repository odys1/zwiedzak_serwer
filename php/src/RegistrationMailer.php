<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

final class RegistrationMailer
{
    public function __construct(private readonly array $config)
    {
    }

    public function sendVerificationCode(string $email, string $code): void
    {
        $this->send(
            $email,
            'Kod weryfikacyjny Zwiedzak',
            "Twoj kod weryfikacyjny: {$code}\n\nKod jest wazny przez 10 minut. Jesli nie rejestrowales konta, zignoruj te wiadomosc."
        );
    }

    public function sendGroupMessage(string $email, string $groupName, string $message): void
    {
        $this->send($email, 'Wiadomosc od grupy Zwiedzak', "Wiadomosc od wlasciciela grupy {$groupName}:\n\n{$message}");
    }

    public function sendPasswordResetCode(string $email, string $code): void
    {
        $this->send(
            $email,
            'Reset hasla Zwiedzak',
            "Kod do ustawienia nowego hasla: {$code}\n\nKod jest wazny przez 10 minut. Jesli nie prosiles o reset hasla, zignoruj te wiadomosc."
        );
    }

    private function send(string $email, string $subject, string $body): void
    {
        $host = $this->config['host'] ?? '';
        $port = $this->config['port'] ?? 0;
        $username = $this->config['username'] ?? '';
        $password = $this->config['password'] ?? '';
        $encryption = $this->config['encryption'] ?? '';
        $fromAddress = $this->config['from_address'] ?? '';
        $fromName = $this->config['from_name'] ?? 'Zwiedzak';

        if (
            !is_string($host) || $host === '' ||
            !is_int($port) || $port < 1 || $port > 65535 ||
            !is_string($username) || $username === '' ||
            !is_string($password) || $password === '' ||
            !in_array($encryption, ['tls', 'ssl'], true) ||
            !is_string($fromAddress) || filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false ||
            !is_string($fromName) || $fromName === ''
        ) {
            throw new EmailDeliveryException('SMTP configuration is incomplete or invalid.');
        }

        try {
            $mailer = new PHPMailer(true);
            $mailer->isSMTP();
            $mailer->Host = $host;
            $mailer->SMTPAuth = true;
            $mailer->Username = $username;
            $mailer->Password = $password;
            $mailer->SMTPSecure = $encryption === 'ssl'
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
            $mailer->Port = $port;
            $mailer->Timeout = 10;
            $mailer->CharSet = PHPMailer::CHARSET_UTF8;
            $mailer->setFrom($fromAddress, $fromName);
            $mailer->addAddress($email);
            $mailer->isHTML(false);
            $mailer->Subject = $subject;
            $mailer->Body = $body;
            $mailer->send();
        } catch (PHPMailerException $error) {
            throw new EmailDeliveryException('SMTP server could not deliver the message.', 0, $error);
        }
    }
}

final class EmailDeliveryException extends RuntimeException
{
}
