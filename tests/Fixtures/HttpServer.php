<?php

namespace AsiaKingTravel\CrmIntake\Tests\Fixtures;

use RuntimeException;

/**
 * Máy chủ HTTP thật trên 127.0.0.1 (php -S). Http::fake() không đi qua lớp xử lý
 * redirect của Guzzle, nên hành vi redirect phải được kiểm trên kết nối thật.
 */
final class HttpServer
{
    public string $url;

    private string $log;

    private string $response;

    /** @var resource */
    private $process;

    public function __construct()
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'crm-intake-log');
        $this->response = (string) tempnam(sys_get_temp_dir(), 'crm-intake-res');

        $port = self::freePort();
        $this->url = 'http://127.0.0.1:'.$port;

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/http-server.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['REQUEST_LOG' => $this->log, 'RESPONSE_FILE' => $this->response]
        );

        if ($process === false) {
            throw new RuntimeException('Không khởi động được máy chủ HTTP giả.');
        }

        $this->process = $process;

        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);

            if ($socket !== false) {
                fclose($socket);

                return;
            }

            usleep(50000);
        }

        $this->stop();

        throw new RuntimeException('Máy chủ HTTP giả không trả lời.');
    }

    public function respond(int $status, string $body = '', ?string $location = null): void
    {
        file_put_contents($this->response, json_encode([
            'status' => $status,
            'body' => $body,
            'location' => $location,
        ]));
    }

    /**
     * @return array<int, array{method: string, uri: string, authorization: ?string, body: string}>
     */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->log)));

        return array_values(array_map(static fn (string $line) => json_decode($line, true), $lines));
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        @unlink($this->log);
        @unlink($this->response);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            throw new RuntimeException('Không xin được cổng trống.');
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
