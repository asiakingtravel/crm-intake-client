<?php

namespace AsiaKingTravel\CrmIntake;

use AsiaKingTravel\CrmIntake\Exceptions\IntakeNotConfigured;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Uid\Ulid;

final class IntakeClient
{
    public const PATH = '/api/v1/crm/intake-submissions';

    /** HTTP status CRM coi là lỗi vĩnh viễn — không retry. */
    private const PERMANENT_STATUSES = [400, 401, 403, 404, 409, 422];

    private const NIL_ULID = '00000000000000000000000000';

    private const MAX_ULID = '7ZZZZZZZZZZZZZZZZZZZZZZZZZ';

    private string $baseUrl;

    private string $token;

    private int $timeout;

    public function __construct(
        string $baseUrl,
        #[\SensitiveParameter] string $token,
        int $timeout = 10
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->token = $token;
        $this->timeout = $timeout;
    }

    public function endpoint(): string
    {
        return $this->baseUrl.self::PATH;
    }

    /**
     * Gửi submission sang CRM. Không ném exception cho lỗi HTTP — trả IntakeResult
     * để caller (hoặc job) quyết định retry.
     *
     * Không đi theo redirect: token và dữ liệu khách chỉ được gửi tới đúng
     * endpoint đã cấu hình.
     */
    public function submit(IntakeSubmission $submission): IntakeResult
    {
        // Đóng băng payload trước khi gửi; lần gửi lại dùng đúng chuỗi JSON này.
        $body = $submission->toJson();

        if ($this->baseUrl === '') {
            throw IntakeNotConfigured::missing('base_url');
        }

        if ($this->token === '') {
            throw IntakeNotConfigured::missing('token');
        }

        try {
            $response = Http::withToken($this->token)
                ->withHeaders(['Accept' => 'application/json'])
                ->timeout($this->timeout)
                ->withoutRedirecting()
                ->withBody($body, 'application/json')
                ->post($this->endpoint());
        } catch (ConnectionException) {
            return $this->finish(new IntakeResult(
                IntakeResult::OUTCOME_TIMEOUT,
                null,
                true,
                $submission->getExternalReference(),
                $submission->getCorrelationId()
            ));
        }

        return $this->finish($this->interpret($response, $submission));
    }

    private function interpret(Response $response, IntakeSubmission $submission): IntakeResult
    {
        $status = $response->status();
        $reference = $submission->getExternalReference();
        $correlationId = $submission->getCorrelationId();

        if ($status === 201 || $status === 200) {
            $identifiers = $this->identifiers($response);

            // Không có submission_ulid hợp lệ thì chưa có gì chứng minh CRM đã
            // nhận: có thể là proxy, trang bảo trì hoặc sai base_url trả lời thay.
            if ($identifiers['submission_ulid'] === null) {
                return new IntakeResult(
                    IntakeResult::OUTCOME_UNCONFIRMED,
                    $status,
                    false,
                    $reference,
                    $correlationId
                );
            }

            return new IntakeResult(
                $status === 201 ? IntakeResult::OUTCOME_ACCEPTED : IntakeResult::OUTCOME_DUPLICATE,
                $status,
                false,
                $reference,
                $correlationId,
                $identifiers['submission_ulid'],
                $identifiers['inquiry_ulid']
            );
        }

        if (in_array($status, self::PERMANENT_STATUSES, true)) {
            return new IntakeResult(
                IntakeResult::OUTCOME_REJECTED,
                $status,
                false,
                $reference,
                $correlationId
            );
        }

        if ($status === 429 || $status >= 500) {
            return new IntakeResult(
                IntakeResult::OUTCOME_UNAVAILABLE,
                $status,
                true,
                $reference,
                $correlationId,
                null,
                null,
                $this->retryAfter($response)
            );
        }

        // Status ngoài hợp đồng DA-121, gồm mọi 3xx: coi là vĩnh viễn để không gửi
        // lặp vô ích. httpStatus giữ đúng status nhận được.
        return new IntakeResult(
            IntakeResult::OUTCOME_REJECTED,
            $status,
            false,
            $reference,
            $correlationId
        );
    }

    /**
     * Chỉ đọc đúng hai định danh từ body thành công; phần còn lại của body
     * không được giữ lại. Định danh sai dạng được coi như không có, nên chuỗi lạ
     * từ phản hồi không lọt vào log hay kết quả.
     *
     * @return array{submission_ulid: ?string, inquiry_ulid: ?string}
     */
    private function identifiers(Response $response): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            return ['submission_ulid' => null, 'inquiry_ulid' => null];
        }

        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;

        return [
            'submission_ulid' => $this->ulid($data['submission_ulid'] ?? null),
            'inquiry_ulid' => $this->ulid($data['inquiry_ulid'] ?? null),
        ];
    }

    /**
     * Toàn 0 (NIL) và 7ZZ…Z (MAX) đúng dạng nhưng không định danh bản ghi nào.
     *
     * @param  mixed  $value
     */
    private function ulid($value): ?string
    {
        if (! is_string($value) || ! Ulid::isValid($value)) {
            return null;
        }

        return in_array(strtoupper($value), [self::NIL_ULID, self::MAX_ULID], true) ? null : $value;
    }

    /**
     * Retry-After: số giây, hoặc HTTP-date.
     */
    private function retryAfter(Response $response): ?int
    {
        $header = trim((string) $response->header('Retry-After'));

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $moment = strtotime($header);

        if ($moment === false) {
            return null;
        }

        $seconds = $moment - (new DateTimeImmutable('now'))->getTimestamp();

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * Log chỉ gồm outcome, http status, submission_ulid, external_reference,
     * correlation_id. Không token, không email/phone/tên/nội dung form.
     */
    private function finish(IntakeResult $result): IntakeResult
    {
        $context = $result->logContext();

        if ($result->successful()) {
            Log::info('crm-intake.submission', $context);
        } elseif ($result->retryable) {
            Log::warning('crm-intake.submission', $context);
        } else {
            Log::error('crm-intake.submission', $context);
        }

        return $result;
    }
}
