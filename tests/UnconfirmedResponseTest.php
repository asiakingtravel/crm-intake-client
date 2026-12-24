<?php

namespace AsiaKingTravel\CrmIntake\Tests;

use AsiaKingTravel\CrmIntake\Exceptions\IntakeRejected;
use AsiaKingTravel\CrmIntake\IntakeClient;
use AsiaKingTravel\CrmIntake\IntakeResult;
use AsiaKingTravel\CrmIntake\Jobs\SendIntakeSubmission;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 200/201 chỉ là thành công khi CRM trả kèm submission_ulid hợp lệ.
 */
class UnconfirmedResponseTest extends TestCase
{
    /**
     * @return array<string, array{int, string}>
     */
    public static function unconfirmed(): array
    {
        $bodies = [
            'body rỗng' => '',
            'không phải JSON' => '<html><body>OK</body></html>',
            'JSON hỏng' => '{"submission_ulid":"'.self::SUBMISSION_ULID.'"',
            'JSON null' => 'null',
            'JSON là chuỗi' => '"'.self::SUBMISSION_ULID.'"',
            'JSON là số' => '1',
            'object rỗng' => '{}',
            'mảng rỗng' => '[]',
            'chỉ có inquiry_ulid' => '{"inquiry_ulid":"'.self::INQUIRY_ULID.'"}',
            'ulid null' => '{"submission_ulid":null}',
            'ulid chuỗi rỗng' => '{"submission_ulid":""}',
            'ulid là số' => '{"submission_ulid":12345678901234567890123456}',
            'ulid là mảng' => '{"submission_ulid":["'.self::SUBMISSION_ULID.'"]}',
            'ulid thiếu một ký tự' => '{"submission_ulid":"'.substr(self::SUBMISSION_ULID, 0, 25).'"}',
            'ulid thừa xuống dòng' => '{"submission_ulid":"'.self::SUBMISSION_ULID.'\n"}',
            'ulid có ký tự ngoài bảng' => '{"submission_ulid":"01K63V8Q9R7YB1C2D3E4F5G6HU"}',
            'ulid vượt ngưỡng' => '{"submission_ulid":"81K63V8Q9R7YB1C2D3E4F5G6H7"}',
            'ulid toàn số 0' => '{"submission_ulid":"00000000000000000000000000"}',
            'ulid lớn nhất' => '{"submission_ulid":"7ZZZZZZZZZZZZZZZZZZZZZZZZZ"}',
            'ulid lớn nhất chữ thường' => '{"submission_ulid":"7zzzzzzzzzzzzzzzzzzzzzzzzz"}',
            'ulid rỗng trong data' => '{"data":{"submission_ulid":""}}',
        ];

        $cases = [];

        foreach ([200, 201] as $status) {
            foreach ($bodies as $name => $body) {
                $cases[$status.' '.$name] = [$status, $body];
            }
        }

        return $cases;
    }

    #[DataProvider('unconfirmed')]
    public function test_success_status_without_a_valid_ulid_is_not_success(int $status, string $body): void
    {
        Http::fake(['*' => Http::response($body, $status)]);

        $result = $this->app->make(IntakeClient::class)->submit($this->submission());

        $this->assertFalse($result->successful());
        $this->assertFalse($result->isDuplicate());
        $this->assertFalse($result->retryable);
        $this->assertSame('unconfirmed', $result->outcome);
        $this->assertSame($status, $result->httpStatus);
        $this->assertNull($result->submissionUlid);
        $this->assertNull($result->inquiryUlid);
    }

    #[DataProvider('unconfirmed')]
    public function test_the_job_fails_visibly_instead_of_dropping_the_lead(int $status, string $body): void
    {
        Http::fake(['*' => Http::response($body, $status)]);

        $failure = null;
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldNotReceive('release');
        $queueJob->shouldReceive('fail')->once()->andReturnUsing(function ($exception) use (&$failure) {
            $failure = $exception;
        });

        $job = new SendIntakeSubmission($this->submission());
        $job->setJob($queueJob);
        $job->handle($this->app->make(IntakeClient::class));

        $this->assertInstanceOf(IntakeRejected::class, $failure);
        $this->assertSame('unconfirmed', $failure->result()->outcome);
        $this->assertStringContainsString('outcome=unconfirmed, http_status='.$status, $failure->getMessage());
        $this->assertStringNotContainsString('rejected', $failure->getMessage());
    }

    #[DataProvider('successStatuses')]
    public function test_a_malformed_identifier_is_never_logged(int $status): void
    {
        Http::fake(['*' => Http::response(['submission_ulid' => self::EMAIL, 'message' => self::CONTENT], $status)]);

        $this->app->make(IntakeClient::class)->submit($this->submission());

        $records = Log::channel('testing')->getLogger()->getHandlers()[0]->getRecords();
        $this->assertCount(1, $records);
        $record = is_array($records[0]) ? $records[0] : $records[0]->toArray();

        $this->assertSame('ERROR', $record['level_name']);
        $this->assertSame('unconfirmed', $record['context']['outcome']);
        $this->assertSame($status, $record['context']['http_status']);
        $this->assertNull($record['context']['submission_ulid']);
        $this->assertSame(
            ['outcome', 'http_status', 'submission_ulid', 'external_reference', 'correlation_id'],
            array_keys($record['context'])
        );

        $json = (string) json_encode($record, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString(self::CONTENT, $json);
    }

    /**
     * @return array<string, array{int, mixed}>
     */
    public static function malformedInquiryUlids(): array
    {
        $values = [
            'giống email' => self::EMAIL,
            'chuỗi rỗng' => '',
            'thiếu một ký tự' => substr(self::INQUIRY_ULID, 0, 25),
            'thừa xuống dòng' => self::INQUIRY_ULID."\n",
            'toàn số 0' => str_repeat('0', 26),
            'lớn nhất' => '7'.str_repeat('Z', 25),
            'là số' => 1,
            'là mảng' => [self::INQUIRY_ULID],
        ];

        $cases = [];

        foreach ([200, 201] as $status) {
            foreach ($values as $name => $value) {
                $cases[$status.' '.$name] = [$status, $value];
            }
        }

        return $cases;
    }

    /**
     * @param  mixed  $inquiryUlid
     */
    #[DataProvider('malformedInquiryUlids')]
    public function test_a_malformed_inquiry_ulid_is_dropped_and_the_submission_still_succeeds(int $status, $inquiryUlid): void
    {
        Http::fake(['*' => Http::response([
            'submission_ulid' => self::SUBMISSION_ULID,
            'inquiry_ulid' => $inquiryUlid,
        ], $status)]);

        $result = $this->app->make(IntakeClient::class)->submit($this->submission());

        $this->assertTrue($result->successful());
        $this->assertSame($status === 200, $result->isDuplicate());
        $this->assertSame(self::SUBMISSION_ULID, $result->submissionUlid);
        $this->assertNull($result->inquiryUlid);
    }

    /**
     * @return array<int, array<int, int>>
     */
    public static function successStatuses(): array
    {
        return [[200], [201]];
    }

    public function test_a_failed_job_retried_later_sends_the_same_bytes(): void
    {
        $submission = $this->submission();
        $stored = serialize(new SendIntakeSubmission($submission));

        Http::fake(['*' => Http::sequence()->push('', 201)->push(['submission_ulid' => self::SUBMISSION_ULID], 200)]);

        $first = Mockery::mock(QueueJob::class);
        $first->shouldReceive('fail')->once();
        $job = unserialize($stored);
        $job->setJob($first);
        $job->handle($this->app->make(IntakeClient::class));

        $this->travel(3)->days();

        $second = Mockery::mock(QueueJob::class);
        $second->shouldNotReceive('fail');
        $second->shouldNotReceive('release');
        $job = unserialize($stored);
        $job->setJob($second);
        $job->handle($this->app->make(IntakeClient::class));

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        $this->assertSame($submission->toJson(), $recorded[0][0]->body());
        $this->assertSame($recorded[0][0]->body(), $recorded[1][0]->body());
    }
}
