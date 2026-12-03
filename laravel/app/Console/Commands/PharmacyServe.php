<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Serve the app on the pharmacy's own network.
 *
 * The phone uses its camera as a barcode scanner, and browsers only give a page the camera over
 * https or on localhost. So --phone starts the normal server on 127.0.0.1 and puts a small TLS
 * proxy in front of it on the machine's LAN address, with a self-signed certificate made here.
 */
class PharmacyServe extends Command
{
    protected $signature = 'pharmacy:serve {--phone : also give a phone on the same Wi-Fi an https address for the camera}
        {--port=8150} {--tls-port=8443}';

    protected $description = 'Serve the pharmacy app (--phone adds an https address so a phone can scan barcodes)';

    public function handle(): int
    {
        $port = (int) $this->option('port');

        if (! $this->option('phone')) {
            $this->line(' <info>http://127.0.0.1:' . $port . '</info>');

            return (int) $this->call('serve', ['--host' => '127.0.0.1', '--port' => $port]);
        }

        $tlsPort = (int) $this->option('tls-port');
        $ip = $this->lanIp();
        [$cert, $key] = $this->certificate($ip);
        $url = 'https://' . $ip . ':' . $tlsPort;
        $this->writePhoneFile($url, $ip, $port);

        $log = storage_path('logs/serve.log');
        $child = proc_open(
            [PHP_BINARY, base_path('artisan'), 'serve', '--host=127.0.0.1', '--port=' . $port],
            [0 => ['file', $log, 'a'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes, base_path()
        );
        if (! is_resource($child)) {
            $this->error('Could not start the app server.');

            return 1;
        }
        $stop = function () use ($child) {
            if (is_resource($child)) {
                @proc_terminate($child);
            }
        };
        register_shutdown_function($stop);
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, function () use ($stop) { $stop(); exit(0); });
            pcntl_signal(SIGTERM, function () use ($stop) { $stop(); exit(0); });
        }

        for ($i = 0; $i < 120; $i++) {
            $s = @stream_socket_client('tcp://127.0.0.1:' . $port, $e, $m, 0.5);
            if ($s) { fclose($s); break; }
            usleep(100000);
        }

        $this->line(' <info>الكمبيوتر:</info> http://127.0.0.1:' . $port);
        $this->line(' <info>الموبايل:  </info> ' . $url);
        $this->line(' افتح الرابط على التليفون وهو على نفس شبكة الواي فاي، ثم من تحذير الشهادة:');
        $this->line(' Advanced / متقدم ← Proceed / المتابعة. ده طبيعي لأن الشهادة معمولة على الجهاز.');
        $this->line(' الباركود بيتقرأ بالكاميرا من شاشة البيع والشراء (زرار 📷 مسح).');
        $this->line(' Ctrl+C يوقف الاتنين.');

        $ctx = stream_context_create(['ssl' => [
            'local_cert' => $cert,
            'local_pk' => $key,
            'verify_peer' => false,
            'allow_self_signed' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLS_SERVER,
        ]]);
        $server = @stream_socket_server('ssl://0.0.0.0:' . $tlsPort, $errno, $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
        if (! $server) {
            $this->error('Could not listen on port ' . $tlsPort . ': ' . $errstr);
            $stop();

            return 1;
        }

        // One TLS connection in front, one plain connection behind; bytes are copied both ways.
        $pairs = [];
        while (true) {
            $read = [$server];
            foreach ($pairs as $p) { $read[] = $p['c']; $read[] = $p['u']; }
            $write = $except = null;
            if (@stream_select($read, $write, $except, 5) === false) { break; }
            foreach ($read as $sock) {
                if ($sock === $server) {
                    $c = @stream_socket_accept($server, 0);
                    if (! $c) { continue; }
                    $u = @stream_socket_client('tcp://127.0.0.1:' . $port, $e, $m, 3);
                    if (! $u) { @fclose($c); continue; }
                    $pairs[(int) $c] = ['c' => $c, 'u' => $u];
                    continue;
                }
                $id = null;
                $other = null;
                foreach ($pairs as $pid => $p) {
                    if ($p['c'] === $sock) { $id = $pid; $other = $p['u']; break; }
                    if ($p['u'] === $sock) { $id = $pid; $other = $p['c']; break; }
                }
                if ($id === null) { continue; }
                $data = @fread($sock, 65536);
                if ($data === '' || $data === false) {
                    @fclose($pairs[$id]['c']);
                    @fclose($pairs[$id]['u']);
                    unset($pairs[$id]);
                    continue;
                }
                @fwrite($other, $data);
            }
        }
        $stop();

        return 0;
    }

    /** The machine's own address on the pharmacy network (no packet is sent). */
    private function lanIp(): string
    {
        $s = @stream_socket_client('udp://8.8.8.8:53', $e, $m, 1);
        if ($s) {
            $name = stream_socket_get_name($s, false);
            fclose($s);
            $ip = $name ? substr($name, 0, (int) strrpos($name, ':')) : '';
            if ($ip && filter_var($ip, FILTER_VALIDATE_IP)) { return $ip; }
        }
        $ip = gethostbyname(gethostname());

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
    }

    /** A self-signed certificate for this address, remade when the address changes. */
    private function certificate(string $ip): array
    {
        $dir = storage_path('app/certs');
        if (! is_dir($dir)) { mkdir($dir, 0775, true); }
        $cert = $dir . '/phone-cert.pem';
        $key = $dir . '/phone-key.pem';
        $stamp = $dir . '/phone-ip.txt';
        if (is_file($cert) && is_file($key) && @file_get_contents($stamp) === $ip) {
            return [$cert, $key];
        }
        $cnf = $dir . '/openssl.cnf';
        file_put_contents($cnf, "[req]\ndistinguished_name=dn\nx509_extensions=v3\nprompt=no\n"
            . "[dn]\nCN=" . $ip . "\n[v3]\nsubjectAltName=IP:" . $ip . ",IP:127.0.0.1,DNS:localhost\n"
            . "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n");
        $opts = ['config' => $cnf, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $pk = openssl_pkey_new($opts);
        $csr = $pk ? openssl_csr_new(['commonName' => $ip], $pk, $opts) : false;
        $crt = $csr ? openssl_csr_sign($csr, null, $pk, 825, $opts, random_int(1, PHP_INT_MAX)) : false;
        if (! $crt) {
            throw new \RuntimeException('Could not create the phone certificate: ' . openssl_error_string());
        }
        openssl_x509_export($crt, $certPem);
        openssl_pkey_export($pk, $keyPem, null, $opts);
        file_put_contents($cert, $certPem);
        file_put_contents($key, $keyPem);
        file_put_contents($stamp, $ip);

        return [$cert, $key];
    }

    /** Where the app tells the user to point the phone (read by the settings screen). */
    private function writePhoneFile(string $url, string $ip, int $port): void
    {
        $dir = storage_path('app');
        if (! is_dir($dir)) { mkdir($dir, 0775, true); }
        file_put_contents($dir . '/phone.json', json_encode([
            'url' => $url, 'ip' => $ip, 'port' => $port, 'at' => now()->toDateTimeString(),
        ], JSON_UNESCAPED_SLASHES));
    }
}
