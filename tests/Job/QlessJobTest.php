<?php

namespace LaravelQless\Tests\Job;

use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;
use LaravelQless\Contracts\JobHandler;
use LaravelQless\Queue\QlessQueue;
use LaravelQless\Tests\Helpers\ModifierTrait;
use LaravelQless\Tests\Stub\JobStub;
use LaravelQless\Tests\Stub\JobWithOutFailedStub;
use Orchestra\Testbench\TestCase;
use LaravelQless\Job\QlessJob;
use Qless\Jobs\BaseJob;
use Qless\Jobs\JobData;

class QlessJobTest extends TestCase
{
    public function testGetJobId(): void
    {
        $jobMock = $this->getJob();
        $jobMock->method('getJid')
            ->willReturn('my-test-jid');

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $jobMock, ''));

        self::assertEquals($job->getJobId(), 'my-test-jid');
    }

    public function testGetData(): void
    {
        $jobMock = $this->getJob();
        $jobMock->method('getData')
            ->willReturn(new JobData(['key' => 'value']));

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $jobMock, ''));

        self::assertEquals($job->getData(), ['key' => 'value']);
    }

    public function testPayload(): void
    {
        $payload = '{"key": "value"}';

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $this->getJob(), $payload));

        self::assertEquals($job->payload(), ['key' => 'value']);
    }

    public function testFireSuccess(): void
    {
        self::markTestSkipped('Refactor class to set `failed` property');
    }

    public function testFireFailed(): void
    {
        self::markTestSkipped('Refactor class to set `failed` property');
    }
    public function testFireFailedWithNotExistentClass(): void
    {
        $jobMock = $this->getJob();
        $jobMock->method('getData')
            ->willReturn(new JobData(['key' => 'value']));

        $jobMock->method('__get')
            ->willReturnCallback(static function (string $name): bool {
                self::assertSame('failed', $name);

                return true;
            });

        $container = $this->getContainer();
        $container->method('make')
            ->willThrowException(new BindingResolutionException());

        $payload = json_encode(['job' => 'Foo@fire']);

        $job = (new QlessJob($container, $this->getQueue(), $this->getJobHandler(), $jobMock, $payload));
        $job->fire();

        self::assertNull($job->getResolvedJob());
    }

    public function testFireFailedWithExistentClass(): void
    {
        $jobMock = $this->getJob();
        $jobMock->method('getData')
            ->willReturn(new JobData(['key' => 'value']));

        $jobMock->method('__get')
            ->willReturnCallback(static function (string $name): bool {
                self::assertSame('failed', $name);

                return true;
            });

        $container = $this->getContainer();
        $container->method('make')
            ->willReturnCallback(static function (string $abstract): JobStub {
                self::assertSame(JobStub::class, $abstract);

                return new JobStub();
            });

        $payload = json_encode(['job' => JobStub::class . '@failed', 'data' => []]);

        $job = (new QlessJob($container, $this->getQueue(), $this->getJobHandler(), $jobMock, $payload));
        $job->fire();

        self::assertNotNull($job->getResolvedJob());
    }

    public function testFireWithNonFailedClass(): void
    {
        $jobMock = $this->getJob();
        $jobMock->method('getData')
            ->willReturn(new JobData(['key' => 'value']));

        $jobMock->method('__get')
            ->willReturnCallback(static function (string $name): bool {
                self::assertSame('failed', $name);

                return true;
            });

        $container = $this->getContainer();
        $container->expects(self::never())->method('make')->with(JobWithOutFailedStub::class)
            ->willReturn(new JobWithOutFailedStub());

        $payload = json_encode(['job' => JobWithOutFailedStub::class . '@failed', 'data' => []]);

        $job = (new QlessJob($container, $this->getQueue(), $this->getJobHandler(), $jobMock, $payload));
        $job->fire();

        self::assertNull($job->getResolvedJob());
    }

    public function testRelease(): void
    {
        $queue = $this->getQueue();
        $queue->expects(self::once())
            ->method('later')
            ->willReturn('job-id');

        $jobMock = $this->getJob();
        $jobMock->method('getData')
            ->willReturn(new JobData(['key' => 'value']));

        $job = (new QlessJob($this->getContainer(), $queue, $this->getJobHandler(), $jobMock, ''));

        self::assertFalse($job->isReleased());

        self::assertEquals($job->release(), 'job-id');

        self::assertTrue($job->isReleased());
    }

    public function testDelete(): void
    {
        $job = $this->getJob();
        $job->expects(self::once())
            ->method('cancel');

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $job, ''));

        $job->delete();
    }

    public function testAttempts(): void
    {
        $job = $this->getJob();
        $job->expects(self::once())
            ->method('getRetries')
            ->willReturn(5);
        $job->expects(self::once())
            ->method('getRemaining')
            ->willReturn(3);

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $job, ''));

        self::assertEquals(3, $job->attempts());
    }

    public function testMaxTries(): void
    {
        $job = $this->getJob();
        $job->expects(self::once())
            ->method('getRetries')
            ->willReturn(10);

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $job, ''));

        self::assertEquals(11, $job->maxTries());
    }

    /**
     * The last attempt (remaining = 0) must stay inside the maxTries budget.
     * Laravel's worker fails a job without running it when attempts() > maxTries(),
     * so attempts() on the last attempt must equal maxTries(), never exceed it.
     */
    public function testFinalAttemptDoesNotExceedMaxTries(): void
    {
        $job = $this->getJob();
        $job->method('getRetries')
            ->willReturn(2);
        $job->method('getRemaining')
            ->willReturn(0);

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $job, ''));

        self::assertEquals(3, $job->attempts());
        self::assertEquals($job->maxTries(), $job->attempts());
    }

    public function testTimeout(): void
    {
        $job = $this->getJob();
        $job->expects(self::once())
            ->method('ttl')
            ->willReturn(123.0);

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $job, ''));

        self::assertEquals($job->timeout(), 123);
    }

    /**
     * @depends testTimeout
     */
    public function testTimeoutAt(): void
    {
        self::markTestSkipped('It is needed to refactor the class');
    }

    public function testGetName(): void
    {
        $job = $this->getJob();
        $job->expects(self::once())
            ->method('getKlass')
            ->willReturn('jobClass');

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $job, ''));

        self::assertEquals($job->getName(), 'jobClass');
    }

    public function testGetQueue(): void
    {
        $job = $this->getJob();
        $job->expects(self::once())
            ->method('getQueue')
            ->willReturn('jobName');

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $job, ''));

        self::assertEquals($job->getQueue(), 'jobName');
    }

    public function testGetRawBody(): void
    {
        $payload = 'raw body';

        $job = (new QlessJob($this->getContainer(), $this->getQueue(), $this->getJobHandler(), $this->getJob(), $payload));

        self::assertEquals($job->getRawBody(), 'raw body');
    }

    /**
     * @return Container|\PHPUnit\Framework\MockObject\MockObject
     */
    private function getContainer()
    {
        return $this->createMock(Container::class);
    }

    /**
     * @return QlessQueue|\PHPUnit\Framework\MockObject\MockObject
     */
    private function getQueue()
    {
        return $this->createMock(QlessQueue::class);
    }

    /**
     * @return JobHandler|\PHPUnit\Framework\MockObject\MockObject
     */
    private function getJobHandler()
    {
        return $this->createMock(JobHandler::class);
    }

    /**
     * @return BaseJob|\PHPUnit\Framework\MockObject\MockObject
     */
    private function getJob()
    {
        return $this->createMock(BaseJob::class);
    }
}
