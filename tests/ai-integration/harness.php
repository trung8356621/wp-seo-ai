<?php

declare(strict_types=1);

/**
 * Minimal runtime test harness: loads WordPress for fixtures (at global scope, as WordPress requires), sends real
 * HTTP requests to the site, records PASS/FAIL/SKIP and always runs fixture cleanup.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$harnessOptions = [];
foreach (array_slice($argv, 1) as $harnessArg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $harnessArg, $harnessMatch) === 1) {
        $harnessOptions[$harnessMatch[1]] = $harnessMatch[2];
    }
}
if (empty($harnessOptions['wp']) || ! is_file(rtrim($harnessOptions['wp'], '/\\').'/wp-load.php') || empty($harnessOptions['base'])) {
    fwrite(STDERR, "Usage: php {$argv[0]} --wp=/path/to/wordpress --base=https://site.test [--resolve=host:port:ip] [--cacert=ca.pem] [--suites=a,b] [--out=report.json]\n");
    exit(2);
}
$harnessHost = (string) parse_url($harnessOptions['base'], PHP_URL_HOST);
$_SERVER['HTTP_HOST'] = $harnessHost;
$_SERVER['SERVER_NAME'] = $harnessHost;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
if (! defined('WP_USE_THEMES')) {
    define('WP_USE_THEMES', false);
}
require rtrim($harnessOptions['wp'], '/\\').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/user.php';

final class Harness
{
    public string $run;

    /** @var array<string, string> */
    private array $options;

    /** @var list<string>|null */
    private ?array $suites;

    /** @var list<array<string, string>> */
    private array $results = [];

    /** @var list<callable> */
    private array $cleanup = [];

    /** @var array<string, array{0: bool, 1: mixed}> */
    private array $savedOptions = [];

    /** @var list<string> */
    private array $secretValues = [];

    private bool $finished = false;

    /**
     * @param  list<string>  $argv
     * @param  list<string>  $known
     */
    public static function boot(array $argv, array $known): self
    {
        global $harnessOptions;
        unset($argv);
        $h = new self();
        $h->options = $harnessOptions;
        $h->run = gmdate('His').'-'.substr(bin2hex(random_bytes(3)), 0, 6);
        $requested = isset($harnessOptions['suites']) ? array_filter(explode(',', $harnessOptions['suites'])) : null;
        if ($requested !== null && array_diff($requested, $known) !== []) {
            fwrite(STDERR, 'Unknown suite: '.implode(',', array_diff($requested, $known))."\n");
            exit(2);
        }
        $h->suites = $requested === null ? null : array_values($requested);
        register_shutdown_function(static function () use ($h): void {
            if (! $h->finished) {
                fwrite(STDERR, "Aborted before finish; running cleanup.\n");
                $h->run_cleanup();
            }
        });
        add_filter('wp_die_handler', static fn () => static function ($message): void {
            throw new RuntimeException('wp_die: '.(is_wp_error($message) ? $message->get_error_code() : wp_strip_all_tags((string) $message)));
        });

        return $h;
    }

    public function suite(string $name): bool
    {
        $run = $this->suites === null || in_array($name, $this->suites, true);
        if ($run) {
            echo "\n== {$name}\n";
        }

        return $run;
    }

    /**
     * @param  list<string>  $values
     */
    public function secrets(array $values): void
    {
        foreach ($values as $value) {
            if (is_string($value) && strlen($value) >= 8) {
                $this->secretValues[] = $value;
            }
        }
    }

    public function on_cleanup(callable $callback): void
    {
        $this->cleanup[] = $callback;
    }

    public function remember_option(string $name): void
    {
        if (! isset($this->savedOptions[$name])) {
            $sentinel = new stdClass();
            $value = get_option($name, $sentinel);
            $this->savedOptions[$name] = [$value !== $sentinel, $value === $sentinel ? null : $value];
            $this->on_cleanup(fn () => $this->restore_option($name));
        }
    }

    public function restore_option(string $name): void
    {
        if (! isset($this->savedOptions[$name])) {
            return;
        }
        [$existed, $value] = $this->savedOptions[$name];
        $existed ? update_option($name, $value, false) : delete_option($name);
    }

    /**
     * Temporary user with an application password; deleted (with any content it authored) on cleanup.
     *
     * @return array{id: int, login: string, basic: string}
     */
    public function user(string $role): array
    {
        $login = 'qa_reg_'.str_replace('-', '_', $this->run).'_'.$role;
        $id = wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(32), 'user_email' => $login.'@example.invalid', 'role' => $role]);
        if (is_wp_error($id)) {
            $this->abort('Cannot create fixture user: '.$id->get_error_message());
        }
        $this->on_cleanup(static fn () => wp_delete_user((int) $id));
        [$password] = WP_Application_Passwords::create_new_application_password((int) $id, ['name' => 'QA regression '.$this->run]);
        $this->secrets([$password, base64_encode($login.':'.$password)]);

        return ['id' => (int) $id, 'login' => $login, 'basic' => 'Authorization: Basic '.base64_encode($login.':'.$password)];
    }

    /**
     * @param  array<string, mixed>|string|null  $body
     * @param  list<string>  $headers
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    public function http(string $method, string $path, $body = null, array $headers = []): array
    {
        return $this->multi([[$method, $path, $body, $headers]])[0];
    }

    /**
     * Sends requests concurrently and returns responses in request order.
     *
     * @param  list<array{0: string, 1: string, 2: mixed, 3: list<string>}>  $requests
     * @return list<array{status: int, headers: array<string, string>, body: string, json: mixed}>
     */
    public function multi(array $requests): array
    {
        $mh = curl_multi_init();
        curl_multi_setopt($mh, CURLMOPT_MAX_TOTAL_CONNECTIONS, max(1, (int) ($this->options['concurrency'] ?? 64)));
        $handles = [];
        foreach ($requests as $i => [$method, $path, $body, $headers]) {
            $url = str_starts_with($path, '@') ? rtrim($this->options['base'], '/').substr($path, 1) : rtrim($this->options['base'], '/').'/wp-json'.$path;
            $c = curl_init($url);
            $h = array_merge(['Accept: application/json'], $headers);
            if ($body !== null) {
                $h[] = 'Content-Type: application/json';
                curl_setopt($c, CURLOPT_POSTFIELDS, is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 180];
            if (! empty($this->options['resolve'])) {
                $opts[CURLOPT_RESOLVE] = [$this->options['resolve']];
            }
            if (! empty($this->options['cacert'])) {
                $opts[CURLOPT_CAINFO] = $this->options['cacert'];
            }
            curl_setopt_array($c, $opts);
            curl_multi_add_handle($mh, $c);
            $handles[$i] = $c;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        $out = [];
        foreach ($handles as $i => $c) {
            $raw = (string) curl_multi_getcontent($c);
            $size = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
            $parsed = [];
            foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $parsed[strtolower(trim($k))] = trim($v);
                }
            }
            $bodyText = substr($raw, $size);
            $out[$i] = ['status' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'headers' => $parsed, 'body' => $bodyText, 'json' => json_decode($bodyText, true)];
            curl_multi_remove_handle($mh, $c);
            curl_close($c);
        }
        curl_multi_close($mh);
        ksort($out);

        return array_values($out);
    }

    /**
     * @param  array{status: int, json: mixed}  $response
     * @param  int|list<int>  $status
     */
    public function expect(string $id, string $desc, array $response, $status, ?string $code = null, ?callable $check = null): bool
    {
        $actualCode = is_array($response['json']) ? (string) ($response['json']['code'] ?? '') : '';
        $pass = in_array($response['status'], (array) $status, true) && ($code === null || $actualCode === $code);
        $note = $response['status'].($actualCode !== '' ? ' '.$actualCode : '');
        if ($pass && $check !== null) {
            $checked = $check($response);
            if ($checked !== true) {
                $pass = false;
                $note .= ' | '.(is_string($checked) ? $checked : 'check failed');
            }
        }

        return $this->record($id, $desc, $pass, $note);
    }

    public function record(string $id, string $desc, bool $pass, string $observed = ''): bool
    {
        $observed = $this->redact($observed);
        $this->results[] = ['id' => $id, 'desc' => $desc, 'result' => $pass ? 'PASS' : 'FAIL', 'observed' => $observed];
        printf("%-4s %-12s %s :: %s\n", $pass ? 'PASS' : 'FAIL', $id, $desc, mb_substr($observed, 0, 200));

        return $pass;
    }

    public function skip(string $id, string $reason): void
    {
        $this->results[] = ['id' => $id, 'desc' => $reason, 'result' => 'SKIP', 'observed' => ''];
        printf("SKIP %-12s %s\n", $id, $reason);
    }

    /**
     * Waits so that the next requests fall early in a fixed window of $window seconds.
     */
    public function wait_window_start(int $window, int $latest): void
    {
        $into = time() % $window;
        if ($into > $latest) {
            sleep($window - $into + 1);
        }
    }

    public function abort(string $message): void
    {
        fwrite(STDERR, "CONFIG: {$message}\n");
        $this->run_cleanup();
        $this->finished = true;
        exit(2);
    }

    public function run_cleanup(): void
    {
        while ($callback = array_pop($this->cleanup)) {
            try {
                $callback();
            } catch (Throwable $error) {
                fwrite(STDERR, 'cleanup: '.$this->redact($error->getMessage())."\n");
            }
        }
    }

    public function finish(): void
    {
        $this->run_cleanup();
        $this->finished = true;
        $counts = array_count_values(array_column($this->results, 'result')) + ['PASS' => 0, 'FAIL' => 0, 'SKIP' => 0];
        $report = ['run' => $this->run, 'finished_at' => gmdate('c'), 'pass' => $counts['PASS'], 'fail' => $counts['FAIL'], 'skip' => $counts['SKIP'], 'results' => $this->results];
        if (! empty($this->options['out'])) {
            file_put_contents($this->options['out'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        printf("\n%d PASS, %d FAIL, %d SKIP\n", $counts['PASS'], $counts['FAIL'], $counts['SKIP']);
        exit($counts['FAIL'] === 0 ? 0 : 1);
    }

    private function redact(string $text): string
    {
        $text = str_replace($this->secretValues, '[REDACTED]', $text);

        return (string) preg_replace('/omiai_[a-f0-9]{8}_[A-Za-z0-9_-]{43}/', '[REDACTED_AI_KEY]', $text);
    }
}
