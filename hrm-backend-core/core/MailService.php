<?php

class MailService {
    private static function loadConfig(): array {
        static $cfg = null;
        if ($cfg !== null) {
            return $cfg;
        }
        $envPath = __DIR__ . '/../.env';
        $env = file_exists($envPath) ? (@parse_ini_file($envPath) ?: []) : [];
        $cfg = [
            'driver' => strtolower(trim((string)($env['MAIL_DRIVER'] ?? getenv('MAIL_DRIVER') ?: ''))),
            'host' => trim((string)($env['MAIL_HOST'] ?? getenv('MAIL_HOST') ?: '')),
            'port' => (int)($env['MAIL_PORT'] ?? getenv('MAIL_PORT') ?: 587),
            'username' => trim((string)($env['MAIL_USERNAME'] ?? getenv('MAIL_USERNAME') ?: '')),
            'password' => (string)($env['MAIL_PASSWORD'] ?? getenv('MAIL_PASSWORD') ?: ''),
            'encryption' => strtolower(trim((string)($env['MAIL_ENCRYPTION'] ?? getenv('MAIL_ENCRYPTION') ?: 'tls'))),
            'from_address' => trim((string)($env['MAIL_FROM_ADDRESS'] ?? getenv('MAIL_FROM_ADDRESS') ?: 'noreply@bsmarthr.local')),
            'from_name' => trim((string)($env['MAIL_FROM_NAME'] ?? getenv('MAIL_FROM_NAME') ?: 'BSmartHR by BENIEVA')),
            'frontend_url' => rtrim(trim((string)($env['FRONTEND_URL'] ?? getenv('FRONTEND_URL') ?: 'http://localhost:5173')), '/'),
        ];
        return $cfg;
    }

    public static function getFrontendUrl(): string {
        $cfg = self::loadConfig();
        return $cfg['frontend_url'];
    }

    /**
     * Sends an email using configured driver (smtp, log, or PHP mail()).
     * Supports optional attachments: [['filename' => string, 'content' => string, 'content_type' => string]].
     * Never throws; returns ['success' => bool, 'error' => ?string].
     */
    public static function send(string $to, string $subject, string $htmlBody, string $textBody = '', array $attachments = []): array {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Invalid recipient email address.'];
        }

        $cfg = self::loadConfig();
        $envDriver = getenv('MAIL_DRIVER');
        $driver = ($envDriver !== false && trim((string)$envDriver) !== '')
            ? strtolower(trim((string)$envDriver))
            : $cfg['driver'];

        if ($driver === 'fail') {
            return ['success' => false, 'uncertain' => false, 'error' => 'Simulated mail transport failure (MAIL_DRIVER=fail).'];
        }

        if ($driver === 'uncertain') {
            return ['success' => false, 'uncertain' => true, 'error' => 'Simulated uncertain SMTP outcome after DATA (MAIL_DRIVER=uncertain).'];
        }

        if ($driver === 'log') {
            $delayMs = (int)(getenv('MAIL_TEST_DELAY_MS') ?: 0);
            if ($delayMs > 0 && $delayMs <= 2000) {
                usleep($delayMs * 1000);
            }
            $logDir = __DIR__ . '/../logs';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }
            $attNames = array_map(fn(array $a): string => (string)($a['filename'] ?? 'attachment'), $attachments);
            $attNote = !empty($attNames) ? ' | ATTACHMENTS: ' . implode(', ', $attNames) : '';
            // Never store plaintext passwords, tokens, or sensitive credentials in log files
            $entry = sprintf(
                "[%s] TO: %s | SUBJECT: %s%s | STATUS: delivered (body omitted for credential security)\n",
                date('Y-m-d H:i:s'),
                $to,
                $subject,
                $attNote
            );
            $written = @file_put_contents($logDir . '/mail.log', $entry, FILE_APPEND | LOCK_EX);
            if ($written === false) {
                return ['success' => false, 'error' => 'Unable to write to mail log file.'];
            }
            return ['success' => true, 'error' => null];
        }

        if ($driver === 'smtp' || ($driver === '' && $cfg['host'] !== '')) {
            return self::sendSmtp($cfg, $to, $subject, $htmlBody, $textBody, $attachments);
        }

        // Default fallback: PHP mail()
        if (!empty($attachments)) {
            $boundary = '=_PEARLO_' . bin2hex(random_bytes(12));
            $headers = [
                'MIME-Version: 1.0',
                'From: ' . self::formatAddress($cfg['from_address'], $cfg['from_name']),
                'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
            ];
            $body = self::buildMultipartBody($boundary, $htmlBody, $attachments);
        } else {
            $headers = [
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'From: ' . self::formatAddress($cfg['from_address'], $cfg['from_name']),
            ];
            $body = $htmlBody;
        }
        $ok = @mail($to, $subject, $body, implode("\r\n", $headers));
        if (!$ok) {
            $lastErr = error_get_last();
            $msg = $lastErr['message'] ?? 'Mail transport unavailable or SMTP server not configured.';
            return ['success' => false, 'error' => $msg];
        }
        return ['success' => true, 'error' => null];
    }

    private static function buildMultipartBody(string $boundary, string $htmlBody, array $attachments): string {
        $parts = [];
        $parts[] = "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody));

        foreach ($attachments as $att) {
            $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($att['filename'] ?? 'document.pdf'));
            $ctype = (string)($att['content_type'] ?? 'application/pdf');
            $content = (string)($att['content'] ?? '');
            $parts[] = "--{$boundary}\r\n"
                . "Content-Type: {$ctype}; name=\"{$filename}\"\r\n"
                . "Content-Disposition: attachment; filename=\"{$filename}\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($content));
        }
        $parts[] = "--{$boundary}--";
        return implode("\r\n", $parts);
    }

    public static function sendOfferLetterEmail(
        string $to,
        array $offer,
        string $acceptUrl,
        string $rejectUrl,
        string $pdfContent,
        string $pdfFilename
    ): array {
        $candName = trim((string)($offer['candidate_name'] ?? 'Candidate'));
        $offerCode = (string)($offer['offer_code'] ?? '');
        $jobTitle = (string)($offer['job_title'] ?? ($offer['designation'] ?? 'Role'));
        $designation = (string)($offer['designation'] ?? $jobTitle);
        $currency = (string)($offer['salary_currency'] ?? 'INR');
        $salaryAmt = isset($offer['salary_amount']) ? number_format((float)$offer['salary_amount'], 2) : '—';
        $salaryFreq = (string)($offer['salary_frequency'] ?? 'Annual');
        $joiningDate = (string)($offer['joining_date'] ?? '—');
        $expiryDate = !empty($offer['expiry_date']) ? (string)$offer['expiry_date'] : '14 days from receipt';

        $safeName = htmlspecialchars($candName, ENT_QUOTES, 'UTF-8');
        $safeCode = htmlspecialchars($offerCode, ENT_QUOTES, 'UTF-8');
        $safeJob = htmlspecialchars($jobTitle, ENT_QUOTES, 'UTF-8');
        $safeDesig = htmlspecialchars($designation, ENT_QUOTES, 'UTF-8');
        $safeSalary = htmlspecialchars("{$currency} {$salaryAmt} ({$salaryFreq})", ENT_QUOTES, 'UTF-8');
        $safeJoining = htmlspecialchars($joiningDate, ENT_QUOTES, 'UTF-8');
        $safeExpiry = htmlspecialchars($expiryDate, ENT_QUOTES, 'UTF-8');
        $safeAccept = htmlspecialchars($acceptUrl, ENT_QUOTES, 'UTF-8');
        $safeReject = htmlspecialchars($rejectUrl, ENT_QUOTES, 'UTF-8');

        $subject = "Offer Letter {$offerCode} – {$designation} | PEARLO HRMS";
        $html = "
            <div style='font-family: Arial, sans-serif; color: #18324B; max-width: 620px; margin: 0 auto; border: 1px solid #DCE6EC; border-radius: 8px; overflow: hidden;'>
                <div style='background-color: #12345A; color: #FFFFFF; padding: 20px 24px;'>
                    <h2 style='margin: 0; font-size: 20px;'>PEARLO HRMS – Offer Letter</h2>
                </div>
                <div style='padding: 24px; background-color: #FFFFFF;'>
                    <p style='margin-top: 0;'>Dear <strong>{$safeName}</strong>,</p>
                    <p>We are pleased to extend an offer of employment for the position of <strong>{$safeDesig}</strong> ({$safeJob}). Your official Offer Letter PDF is attached to this email.</p>
                    <table style='width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px;'>
                        <tr><td style='padding: 8px; border: 1px solid #DCE6EC; background: #F8FAFC; font-weight: 600;'>Offer Reference</td><td style='padding: 8px; border: 1px solid #DCE6EC;'>{$safeCode}</td></tr>
                        <tr><td style='padding: 8px; border: 1px solid #DCE6EC; background: #F8FAFC; font-weight: 600;'>Designation</td><td style='padding: 8px; border: 1px solid #DCE6EC;'>{$safeDesig}</td></tr>
                        <tr><td style='padding: 8px; border: 1px solid #DCE6EC; background: #F8FAFC; font-weight: 600;'>Compensation</td><td style='padding: 8px; border: 1px solid #DCE6EC;'>{$safeSalary}</td></tr>
                        <tr><td style='padding: 8px; border: 1px solid #DCE6EC; background: #F8FAFC; font-weight: 600;'>Joining Date</td><td style='padding: 8px; border: 1px solid #DCE6EC;'>{$safeJoining}</td></tr>
                        <tr><td style='padding: 8px; border: 1px solid #DCE6EC; background: #F8FAFC; font-weight: 600;'>Valid Until</td><td style='padding: 8px; border: 1px solid #DCE6EC;'>{$safeExpiry}</td></tr>
                    </table>
                    <p>Please review the attached PDF and select one of the options below. Clicking either button will open a secure confirmation page where you will confirm your choice:</p>
                    <p style='margin: 24px 0; text-align: center;'>
                        <a href='{$safeAccept}' style='display: inline-block; background-color: #0FA6A6; color: #FFFFFF; text-decoration: none; padding: 12px 22px; border-radius: 6px; font-weight: 600; margin-right: 12px;'>Accept Offer</a>
                        <a href='{$safeReject}' style='display: inline-block; background-color: #DC2626; color: #FFFFFF; text-decoration: none; padding: 12px 22px; border-radius: 6px; font-weight: 600;'>Reject Offer</a>
                    </p>
                    <p style='font-size: 12px; color: #64748B;'>This link is single-use and will not update your offer status until you explicitly confirm on the response page.</p>
                </div>
            </div>
        ";

        return self::send(
            $to,
            $subject,
            $html,
            "Offer Letter {$offerCode} for {$designation}. Accept: {$acceptUrl} | Reject: {$rejectUrl}",
            [[
                'filename' => $pdfFilename,
                'content' => $pdfContent,
                'content_type' => 'application/pdf',
            ]]
        );
    }

    public static function sendCredentialsEmail(string $to, string $employeeName, string $employeeCode, string $plainPassword): array {
        $safeName = htmlspecialchars($employeeName, ENT_QUOTES, 'UTF-8');
        $safeCode = htmlspecialchars($employeeCode, ENT_QUOTES, 'UTF-8');
        $safeEmail = htmlspecialchars($to, ENT_QUOTES, 'UTF-8');
        $safePassword = htmlspecialchars($plainPassword, ENT_QUOTES, 'UTF-8');
        $loginUrl = self::getFrontendUrl() . '/login';
        $safeLoginUrl = htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8');

        $subject = 'Your BSmartHR Login Credentials';
        $html = "
            <div style='font-family: Arial, sans-serif; color: #18324B; max-width: 600px; margin: 0 auto; border: 1px solid #DCE6EC; border-radius: 8px; overflow: hidden;'>
                <div style='background-color: #12345A; color: #FFFFFF; padding: 20px 24px;'>
                    <h2 style='margin: 0; font-size: 20px;'>BSmartHR by BENIEVA</h2>
                </div>
                <div style='padding: 24px; background-color: #FFFFFF;'>
                    <p style='margin-top: 0;'>Hello <strong>{$safeName}</strong>,</p>
                    <p>Your employee profile (Employee ID: <strong>{$safeCode}</strong>) and login account have been created in BSmartHR.</p>
                    <div style='background-color: #F4F8FA; border: 1px solid #DCE6EC; border-radius: 6px; padding: 14px 16px; margin: 16px 0;'>
                        <p style='margin: 0 0 6px 0;'><strong>Login Email:</strong> {$safeEmail}</p>
                        <p style='margin: 0;'><strong>Password:</strong> {$safePassword}</p>
                    </div>
                    <p>You can sign in immediately using the button below:</p>
                    <p style='margin: 24px 0;'>
                        <a href='{$safeLoginUrl}' style='background-color: #0FA6A6; color: #FFFFFF; padding: 12px 22px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;'>Sign In to BSmartHR</a>
                    </p>
                    <p style='font-size: 13px; color: #64748B;'>For security, please change your password after signing in or contact your administrator if you need assistance.</p>
                </div>
            </div>
        ";
        $text = "Hello {$employeeName},\n\nYour BSmartHR employee profile ({$employeeCode}) and login account have been created.\nLogin Email: {$to}\nPassword: {$plainPassword}\nSign in at: {$loginUrl}\n";

        return self::send($to, $subject, $html, $text);
    }

    public static function sendPasswordResetEmail(string $to, string $userName, string $resetLink, int $expiryMinutes = 15): array {
        $safeName = htmlspecialchars($userName, ENT_QUOTES, 'UTF-8');
        $safeLink = htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8');

        $subject = 'BSmartHR Password Reset Request';
        $html = "
            <div style='font-family: Arial, sans-serif; color: #18324B; max-width: 600px; margin: 0 auto; border: 1px solid #DCE6EC; border-radius: 8px; overflow: hidden;'>
                <div style='background-color: #12345A; color: #FFFFFF; padding: 20px 24px;'>
                    <h2 style='margin: 0; font-size: 20px;'>BSmartHR by BENIEVA</h2>
                </div>
                <div style='padding: 24px; background-color: #FFFFFF;'>
                    <p style='margin-top: 0;'>Hello <strong>{$safeName}</strong>,</p>
                    <p>We received a request to change the password for your BSmartHR account.</p>
                    <p>Click the button below to set a new password. This link is single-use and will expire in <strong>{$expiryMinutes} minutes</strong>.</p>
                    <p style='margin: 24px 0;'>
                        <a href='{$safeLink}' style='background-color: #0FA6A6; color: #FFFFFF; padding: 12px 22px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;'>Reset Password</a>
                    </p>
                    <p style='font-size: 13px; color: #64748B;'>If the button does not work, copy and paste this link into your browser:<br><a href='{$safeLink}' style='color: #12345A;'>{$safeLink}</a></p>
                    <hr style='border: none; border-top: 1px solid #DCE6EC; margin: 20px 0;'>
                    <p style='font-size: 12px; color: #64748B; margin-bottom: 0;'>If you did not request a password change, please ignore this email. Your password will remain unchanged.</p>
                </div>
            </div>
        ";
        $text = "Hello {$userName},\n\nWe received a request to change your BSmartHR password.\nUse this single-use link within {$expiryMinutes} minutes:\n{$resetLink}\n\nIf you did not request this, please ignore this email.\n";

        return self::send($to, $subject, $html, $text);
    }

    private static function formatAddress(string $email, string $name): string {
        if ($name === '') {
            return $email;
        }
        $cleanName = str_replace(["\r", "\n", '"'], '', $name);
        return "\"{$cleanName}\" <{$email}>";
    }

    private static function sendSmtp(array $cfg, string $to, string $subject, string $htmlBody, string $textBody, array $attachments = []): array {
        $host = $cfg['host'];
        $port = $cfg['port'] ?: 587;
        $encryption = $cfg['encryption'];
        if ($host === '') {
            return ['success' => false, 'error' => 'SMTP host is not configured.'];
        }

        $remote = ($encryption === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 10);
        if (!$socket) {
            return ['success' => false, 'error' => "SMTP connection failed: {$errstr} ({$errno})"];
        }
        stream_set_timeout($socket, 10);

        $readCode = function() use ($socket): array {
            $resp = '';
            while ($line = fgets($socket, 515)) {
                $resp .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            $code = (int)substr($resp, 0, 3);
            return [$code, trim($resp)];
        };

        $cmd = function(string $command) use ($socket, $readCode): array {
            fwrite($socket, $command . "\r\n");
            return $readCode();
        };

        try {
            [$code, $msg] = $readCode();
            if ($code !== 220) {
                fclose($socket);
                return ['success' => false, 'error' => "SMTP greeting failed: {$msg}"];
            }

            [$code, $msg] = $cmd('EHLO localhost');
            if ($code !== 250) {
                fclose($socket);
                return ['success' => false, 'error' => "SMTP EHLO failed: {$msg}"];
            }

            if ($encryption === 'tls') {
                [$code, $msg] = $cmd('STARTTLS');
                if ($code !== 220) {
                    fclose($socket);
                    return ['success' => false, 'error' => "SMTP STARTTLS failed: {$msg}"];
                }
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    fclose($socket);
                    return ['success' => false, 'error' => 'SMTP TLS negotiation failed.'];
                }
                [$code, $msg] = $cmd('EHLO localhost');
                if ($code !== 250) {
                    fclose($socket);
                    return ['success' => false, 'error' => "SMTP EHLO after TLS failed: {$msg}"];
                }
            }

            if ($cfg['username'] !== '') {
                [$code, $msg] = $cmd('AUTH LOGIN');
                if ($code !== 334) {
                    fclose($socket);
                    return ['success' => false, 'error' => "SMTP AUTH LOGIN failed: {$msg}"];
                }
                [$code, $msg] = $cmd(base64_encode($cfg['username']));
                if ($code !== 334) {
                    fclose($socket);
                    return ['success' => false, 'error' => "SMTP username rejected: {$msg}"];
                }
                [$code, $msg] = $cmd(base64_encode($cfg['password']));
                if ($code !== 235) {
                    fclose($socket);
                    return ['success' => false, 'error' => "SMTP authentication failed: {$msg}"];
                }
            }

            [$code, $msg] = $cmd('MAIL FROM:<' . $cfg['from_address'] . '>');
            if ($code !== 250) {
                fclose($socket);
                return ['success' => false, 'error' => "SMTP MAIL FROM failed: {$msg}"];
            }

            [$code, $msg] = $cmd('RCPT TO:<' . $to . '>');
            if ($code !== 250 && $code !== 251) {
                fclose($socket);
                return ['success' => false, 'error' => "SMTP RCPT TO failed: {$msg}"];
            }

            [$code, $msg] = $cmd('DATA');
            if ($code !== 354) {
                fclose($socket);
                return ['success' => false, 'error' => "SMTP DATA failed: {$msg}"];
            }

            if (!empty($attachments)) {
                $boundary = '=_PEARLO_' . bin2hex(random_bytes(12));
                $headers = [
                    'From: ' . self::formatAddress($cfg['from_address'], $cfg['from_name']),
                    'To: <' . $to . '>',
                    'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
                    'MIME-Version: 1.0',
                    'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
                ];
                $payload = implode("\r\n", $headers) . "\r\n\r\n" . self::buildMultipartBody($boundary, $htmlBody, $attachments) . "\r\n.";
            } else {
                $headers = [
                    'From: ' . self::formatAddress($cfg['from_address'], $cfg['from_name']),
                    'To: <' . $to . '>',
                    'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
                    'MIME-Version: 1.0',
                    'Content-Type: text/html; charset=UTF-8',
                    'Content-Transfer-Encoding: base64',
                ];
                $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody)) . "\r\n.";
            }
            [$code, $msg] = $cmd($payload);
            $meta = stream_get_meta_data($socket);
            $timedOut = !empty($meta['timed_out']);
            $cmd('QUIT');
            fclose($socket);

            if ($timedOut || $code === 0) {
                return ['success' => false, 'uncertain' => true, 'error' => 'SMTP timeout or connection drop after message DATA; delivery outcome is uncertain.'];
            }
            if ($code !== 250) {
                return ['success' => false, 'uncertain' => false, 'error' => "SMTP message rejected: {$msg}"];
            }
            return ['success' => true, 'error' => null];
        } catch (Throwable $e) {
            if (is_resource($socket)) {
                @fclose($socket);
            }
            return ['success' => false, 'error' => 'SMTP error: ' . $e->getMessage()];
        }
    }
}
