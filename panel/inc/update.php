<?php

final class PanelUpdateException extends RuntimeException
{
}

final class PanelAppUpdate
{
    private const GIT = '/usr/bin/git';
    private const PHP_CLI = '/usr/bin/php8.2';
    private const SOURCE = 'https://github.com/infowild/mirzabot.git';
    private const REF = 'refs/mirzabot/panel-update';

    private float $deadline;

    public function __construct(private readonly string $project)
    {
        $this->deadline = microtime(true) + 90;
    }

    public static function allowed(PDO $pdo, string $username, string $owner): bool
    {
        if (!ctype_digit($owner) || ltrim($owner, '0') === '') {
            return false;
        }
        $matches = db_fetchAll($pdo, 'SELECT id_admin FROM admin WHERE username = ? LIMIT 2', [$username]);
        return count($matches) === 1 && (string) $matches[0]['id_admin'] === $owner;
    }

    public function installed(): string
    {
        if (!function_exists('proc_open') || !is_executable(self::GIT) || !is_executable(self::PHP_CLI) ||
            !is_dir($this->project . '/.git')) {
            throw new PanelUpdateException('ابزارهای Git و PHP 8.2 CLI یا پوشهٔ مخزن روی سرور در دسترس نیستند.');
        }
        if (realpath($this->git(['rev-parse', '--show-toplevel'])) !== realpath($this->project) ||
            $this->git(['symbolic-ref', '--quiet', '--short', 'HEAD']) !== 'main') {
            throw new PanelUpdateException('نسخهٔ فعال سرور باید روی شاخهٔ main باشد.');
        }
        return $this->revision('HEAD');
    }

    public function check(): array
    {
        return $this->locked(function (): array {
            $base = $this->installed();
            if ($this->git(['ls-remote', '--get-url', self::SOURCE]) !== self::SOURCE) {
                throw new PanelUpdateException('نشانی منبع در تنظیمات Git سرور بازنویسی شده است.');
            }
            $this->git(
                ['fetch', '--no-tags', '--no-recurse-submodules', '--no-write-fetch-head',
                    self::SOURCE, '+refs/heads/main:' . self::REF],
                'دریافت نسخه از مخزن میرزابات ناموفق بود. دسترسی سرور به GitHub و مجوز پوشهٔ مخزن را بررسی کنید.'
            );
            $target = $this->revision(self::REF);
            $this->requireFastForward($base, $target);
            return ['base' => $base, 'target' => $target];
        });
    }

    public function apply(array $candidate): string
    {
        return $this->locked(function () use ($candidate): string {
            $base = $this->installed();
            $target = $this->revision(self::REF);
            if (($candidate['base'] ?? null) !== $base || ($candidate['target'] ?? null) !== $target || $base === $target) {
                throw new PanelUpdateException('نسخهٔ مبنا یا نسخهٔ پیشنهادی تغییر کرده است. دوباره بررسی کنید.');
            }
            $this->requireFastForward($base, $target);

            $incoming = $this->paths(['diff', '--name-only', '--no-renames', '-z', $base, $target, '--']);
            $local = array_fill_keys(array_merge(
                $this->paths(['diff', '--name-only', '--no-renames', '-z', 'HEAD', '--']),
                $this->paths(['diff', '--cached', '--name-only', '--no-renames', '-z', 'HEAD', '--'])
            ), true);
            foreach ($incoming as $path) {
                if (isset($local[$path])) {
                    throw new PanelUpdateException('نسخهٔ جدید با فایل‌های تغییرکرده روی سرور تداخل دارد. ادغام این نسخه از ترمینال لازم است.');
                }
                if (preg_match('~^(?:config\.php$|storage/|(?:cronbot/)?error_log$|cronbot/(?:info$|users\.json(?:\.tmp)?$|sendmessage\.(?:cancel|lock)$|backup(?:[_.]|\.log$)))~i', $path)) {
                    throw new PanelUpdateException('نسخهٔ جدید شامل تغییر فایل تنظیمات یا داده‌های زمان اجراست. بررسی از ترمینال لازم است.');
                }
            }

            $retained = $this->paths(['diff', '--name-only', '--no-renames', '--diff-filter=ACMRT', '-z', $base, $target, '--']);
            foreach ($retained as $path) {
                if (str_ends_with(strtolower($path), '.php')) {
                    $this->lint($target, $path);
                }
            }
            if ($this->installed() !== $base) {
                throw new PanelUpdateException('نسخهٔ نصب‌شده در حین بررسی عوض شد. دوباره بررسی کنید.');
            }
            [$status] = $this->run($this->gitCommand(
                ['merge', '--ff-only', '--no-autostash', '--no-overwrite-ignore', $target]
            ), allowCompletion: true);
            if ($status !== 0) {
                throw new PanelUpdateException('نصب نسخه انجام نشد. فایل‌های محلی، تداخل مسیرها یا مجوز Git سرور را بررسی کنید.');
            }
            return $this->revision('HEAD');
        });
    }

    private function lint(string $revision, string $path): void
    {
        $file = tmpfile();
        if ($file === false) {
            throw new PanelUpdateException('ساخت فایل موقت برای بررسی نسخه ناموفق بود.');
        }
        try {
            [$status] = $this->run($this->gitCommand(['cat-file', 'blob', "$revision:$path"]), $file);
            if ($status !== 0 || $this->run([self::PHP_CLI, '-n', '-l', stream_get_meta_data($file)['uri']])[0] !== 0) {
                throw new PanelUpdateException('بررسی نحوی فایل‌های PHP نسخهٔ جدید ناموفق بود.');
            }
        } finally {
            fclose($file);
        }
    }

    private function requireFastForward(string $base, string $target): void
    {
        [$status] = $this->run($this->gitCommand(['merge-base', '--is-ancestor', $base, $target]));
        if ($status !== 0) {
            throw new PanelUpdateException('تاریخچهٔ نسخهٔ سرور و مخزن به بررسی از ترمینال نیاز دارد.');
        }
    }

    private function revision(string $ref): string
    {
        $revision = $this->git(['rev-parse', '--verify', $ref . '^{commit}']);
        if (!preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $revision)) {
            throw new PanelUpdateException('شناسهٔ نسخه معتبر نیست.');
        }
        return $revision;
    }

    private function paths(array $arguments): array
    {
        [$status, $output] = $this->run($this->gitCommand($arguments));
        if ($status !== 0) {
            throw new PanelUpdateException('بررسی فایل‌های مخزن ناموفق بود.');
        }
        return $output === '' ? [] : explode("\0", rtrim($output, "\0"));
    }

    private function locked(callable $operation): mixed
    {
        $lock = @fopen($this->project . '/.git/mirzabot-panel-update.lock', 'c');
        if ($lock === false) {
            throw new PanelUpdateException('پنل اجازهٔ نوشتن در مخزن Git سرور را ندارد.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new PanelUpdateException('یک درخواست به‌روزرسانی دیگر در حال اجراست.');
            }
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    private function git(array $arguments, string $error = 'بررسی مخزن Git سرور ناموفق بود.'): string
    {
        [$status, $output] = $this->run($this->gitCommand($arguments));
        if ($status !== 0) {
            throw new PanelUpdateException($error);
        }
        return trim($output);
    }

    private function gitCommand(array $arguments): array
    {
        return [
            self::GIT, '-C', $this->project,
            '-c', 'core.hooksPath=/dev/null', '-c', 'credential.helper=',
            '-c', 'core.fsmonitor=false',
            '-c', 'protocol.allow=never', '-c', 'protocol.https.allow=always',
            '-c', 'http.sslVerify=true', '-c', 'http.followRedirects=false',
            '-c', 'http.lowSpeedLimit=1', '-c', 'http.lowSpeedTime=20',
            '-c', 'maintenance.auto=false', '-c', 'gc.auto=0', '-c', 'submodule.recurse=false',
            ...$arguments,
        ];
    }

    private function run(array $command, $destination = null, bool $allowCompletion = false): array
    {
        if (microtime(true) >= $this->deadline) {
            throw new PanelUpdateException('زمان بررسی نسخه به پایان رسید.');
        }
        $output = $destination ?? tmpfile();
        if ($output === false) {
            throw new PanelUpdateException('فضای موقت بررسی نسخه در دسترس نیست.');
        }
        try {
            $discard = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $environment = array_filter(getenv(), static fn ($name) => !str_starts_with($name, 'GIT_'), ARRAY_FILTER_USE_KEY);
            $environment['GIT_CONFIG_NOSYSTEM'] = '1';
            $environment['GIT_CONFIG_GLOBAL'] = $discard;
            $environment['GIT_TERMINAL_PROMPT'] = '0';
            $process = @proc_open($command, [0 => ['file', $discard, 'r'], 1 => $output, 2 => ['file', $discard, 'w']],
                $pipes, $this->project, $environment);
            if ($process === false) {
                throw new PanelUpdateException('اجرای بررسی Git روی سرور ممکن نیست.');
            }
            do {
                $state = proc_get_status($process);
                if (!$state['running']) {
                    break;
                }
                if (!$allowCompletion && microtime(true) >= $this->deadline) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new PanelUpdateException('اجرای به‌روزرسانی بیش از حد طول کشید. وضعیت نسخه را دوباره بررسی کنید.');
                }
                usleep(25000);
            } while (true);
            proc_close($process);
            if ($destination !== null) {
                return [$state['exitcode'], ''];
            }
            rewind($output);
            return [$state['exitcode'], (string) stream_get_contents($output)];
        } finally {
            if ($destination === null) {
                fclose($output);
            }
        }
    }
}
