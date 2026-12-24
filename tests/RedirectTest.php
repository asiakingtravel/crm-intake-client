<?php

namespace AsiaKingTravel\CrmIntake\Tests;

use AsiaKingTravel\CrmIntake\Exceptions\IntakeRejected;
use AsiaKingTravel\CrmIntake\IntakeClient;
use AsiaKingTravel\CrmIntake\IntakeResult;
use AsiaKingTravel\CrmIntake\Jobs\SendIntakeSubmission;
use AsiaKingTravel\CrmIntake\Tests\Fixtures\HttpServer;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Redirect kiểm trên kết nối HTTP thật: token và dữ liệu khách không được đi tới
 * địa chỉ nào ngoài endpoint đã cấu hình.
 */
class RedirectTest extends TestCase
{
    private HttpServer $crm;

    private HttpServer $elsewhere;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crm = new HttpServer();
        $this->elsewhere = new HttpServer();

        config(['crm-intake.base_url' => $this->crm->url]);
        $this->app->forgetInstance(IntakeClient::class);
    }

    protected function tearDown(): void
    {
        $this->crm->stop();
        $this->elsewhere->stop();

        parent::tearDown();
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function redirects(): array
    {
        $cases = [];

        foreach ([301, 302, 303, 307, 308] as $status) {
            $cases[$status.' sang máy khác'] = [$status, false];
            $cases[$status.' trong cùng máy'] = [$status, true];
        }

        return $cases;
    }

    #[DataProvider('redirects')]
    public function test_a_redirect_is_never_followed(int $status, bool $sameHost): void
    {
        $location = ($sameHost ? $this->crm->url : $this->elsewhere->url).'/moved';
        $this->crm->respond($status, '', $location);

        $submission = $this->submission();
        $result = $this->app->make(IntakeClient::class)->submit($submission);

        $requests = $this->crm->requests();
        $this->assertCount(1, $requests, 'Chỉ được có đúng một request.');
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('Bearer '.self::TOKEN, $requests[0]['authorization']);
        $this->assertSame($submission->toJson(), $requests[0]['body']);
        $this->assertSame([], $this->elsewhere->requests(), 'Token và dữ liệu khách không được sang máy khác.');

        $this->assertSame(IntakeResult::OUTCOME_REJECTED, $result->outcome);
        $this->assertSame($status, $result->httpStatus);
        $this->assertFalse($result->successful());
        $this->assertFalse($result->retryable);
        $this->assertNull($result->submissionUlid);

        $log = (string) json_encode(array_map(
            static fn ($record) => is_array($record) ? $record : $record->toArray(),
            Log::channel('testing')->getLogger()->getHandlers()[0]->getRecords()
        ), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('"http_status":'.$status, $log);
        $this->assertStringNotContainsString('/moved', $log);
    }

    #[DataProvider('redirects')]
    public function test_a_redirect_fails_the_job_visibly(int $status, bool $sameHost): void
    {
        $this->crm->respond($status, '', ($sameHost ? $this->crm->url : $this->elsewhere->url).'/moved');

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
        $this->assertSame($status, $failure->result()->httpStatus);
        $this->assertStringContainsString('http_status='.$status, $failure->getMessage());
        $this->assertStringNotContainsString('/moved', $failure->getMessage());
    }
}
