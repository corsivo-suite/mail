<?php

// Standalone: php tests/smtp-account-isolation.php
namespace PHPMailer\PHPMailer {
	class PHPMailer {
		const ENCRYPTION_SMTPS = 'ssl';
		const ENCRYPTION_STARTTLS = 'tls';
		public $Host = 'localhost';
		public $Port = 25;
		public $SMTPSecure = '';
		public $SMTPAutoTLS = true;
		public $SMTPAuth = false;
		public $Username = '';
		public $Password = '';
		public $Timeout = 30;
		public $Mailer = 'mail';
		public $From = '';
		public $FromName = '';
		public $smtp;
		public function __construct() { $this->smtp = (object) ['connected' => false, 'Timelimit' => 30, 'closed' => 0]; }
		public function isSMTP() { $this->Mailer = 'smtp'; }
		public function getSMTPInstance() { return $this->smtp; }
		public function smtpClose() {
			if ($this->smtp->connected) { $this->smtp->closed++; }
			$this->smtp->connected = false;
		}
		public function setFrom($email, $name, $auto = true) { $this->From = $email; $this->FromName = $name; }
	}
}

namespace CorsivoMail\Accounts {
	function password($account) { return $account['smtp_pass']; }
}

namespace {
	define('ABSPATH', __DIR__);
	function add_action(...$args) {}
	function add_filter(...$args) {}
	function apply_filters($hook, $value) { return $value; }
	require dirname(__DIR__) . '/includes/smtp/phpmailer.php';
	$passes = 0;
	function check($condition, $message) {
		if (!$condition) { throw new RuntimeException($message); }
		$GLOBALS['passes']++;
	}
	$first = [
		'id' => 'first', 'smtp_host' => 'first.example.invalid', 'smtp_port' => 587,
		'smtp_secure' => 'tls', 'smtp_auth' => true, 'smtp_user' => 'first', 'smtp_pass' => 'first-secret',
		'from_email' => 'first@example.invalid', 'from_name' => 'First',
	];
	$mailer = new \PHPMailer\PHPMailer\PHPMailer();
	\CorsivoMail\Smtp\with_account($first, fn() => \CorsivoMail\Smtp\configure($mailer));
	check($mailer->Host === $first['smtp_host'] && $mailer->Password === 'first-secret', 'First SMTP account was not selected.');
	$mailer->smtp->connected = true; // A prior send with SMTPKeepAlive enabled.
	\CorsivoMail\Smtp\with_account($first, fn() => \CorsivoMail\Smtp\configure($mailer));
	check($mailer->smtp->connected && $mailer->smtp->closed === 0, 'The same SMTP account unnecessarily lost its connection.');
	$second = array_merge($first, ['id' => 'second', 'smtp_host' => 'second.example.invalid', 'smtp_user' => 'second', 'smtp_pass' => 'second-secret']);
	\CorsivoMail\Smtp\with_account($second, fn() => \CorsivoMail\Smtp\configure($mailer));
	check(!$mailer->smtp->connected && $mailer->smtp->closed === 1, 'A different account retained the first account\'s authenticated SMTP session.');
	check($mailer->Username === 'second' && $mailer->Password === 'second-secret', 'The second SMTP credentials were not installed.');
	$mailer->smtp->connected = true;
	$relay = array_merge($second, ['smtp_auth' => false, 'smtp_secure' => 'none']);
	\CorsivoMail\Smtp\with_account($relay, fn() => \CorsivoMail\Smtp\configure($mailer));
	check(!$mailer->SMTPAuth && $mailer->Username === '' && $mailer->Password === '', 'An unauthenticated relay retained previous credentials.');
	check(!$mailer->smtp->connected && !$mailer->SMTPAutoTLS && $mailer->SMTPSecure === '', 'The relay reused an authenticated connection or wrong security settings.');
	\CorsivoMail\Smtp\with_account($second, fn() => \CorsivoMail\Smtp\configure($mailer));
	check($mailer->SMTPAutoTLS && $mailer->SMTPSecure === 'tls', 'TLS configuration leaked from the previous unencrypted account.');
	check($GLOBALS['corsivo_mail_active_account'] === null, 'The active SMTP account leaked beyond its scope.');
	echo "PASS: {$passes} SMTP account checks\n";
}
