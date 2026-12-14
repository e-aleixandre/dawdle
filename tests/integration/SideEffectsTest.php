<?php

declare(strict_types=1);

namespace Dawdle\Tests\SideEffects;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Dawdle\Tests\Support\Retries;
use Orchestra\Testbench\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Email;

require_once __DIR__ . '/Support/Retries.php';

class RecordJob
{
    public static array $ran = [];

    public function __construct(private readonly string $payload)
    {
    }

    public function handle(): void
    {
        self::$ran[] = $this->payload;
    }
}

final class RetryingJob
{
    public function handle(): void
    {
        Retries::exhaust();
    }
}

final class QueuedJob extends RecordJob implements ShouldQueue
{
    use Queueable;
}

final class SideEffectsTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('mail.default', 'array');
        $app['config']->set('queue.default', 'sync');
    }

    protected function setUp(): void
    {
        parent::setUp();
        RecordJob::$ran = [];
    }

    public function testLaravelMailer(): void
    {
        Mail::raw('canary body', fn ($m) => $m->to('canary@example.test')->subject('canary subject'));
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        self::assertCount(1, $messages);
        self::assertStringContainsString('canary subject', $messages[0]->getOriginalMessage()->toString());
    }

    public function testSymfonyMailer(): void
    {
        $events = new EventDispatcher();
        $events->addListener(SentMessageEvent::class, static function (SentMessageEvent $event) use (&$sent): void {
            $sent = $event->getMessage();
        });
        $email = (new Email())->from('canary-from@example.test')->to('canary-to@example.test')->text('canary body');
        (new Mailer(new NullTransport($events)))->send($email);
        self::assertStringContainsString('canary body', $sent->toString());
    }

    public function testBlade(): void
    {
        $dir = sys_get_temp_dir() . '/dawdle-blade-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            config(['view.compiled' => $dir]);
            self::assertStringContainsString('$name', Blade::compileString('Hello {{ $name }}'));
            $html = Blade::render('<p>{{ $secret }}</p>', ['secret' => 'canary <b>']);
            self::assertSame('<p>canary &lt;b&gt;</p>', $html);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function testInlineBus(): void
    {
        Bus::dispatch(new RecordJob('canary-dispatch'));
        Bus::dispatchSync(new RecordJob('canary-sync'));
        self::assertSame(['canary-dispatch', 'canary-sync'], RecordJob::$ran);
    }

    public function testRetriesInsideJob(): void
    {
        Bus::dispatchSync(new RetryingJob());
        self::assertSame([], RecordJob::$ran);
    }

    public function testSyncQueue(): void
    {
        Bus::dispatch(new QueuedJob('canary-queued'));
        Queue::push(new QueuedJob('canary-push'));
        self::assertSame(['canary-queued', 'canary-push'], RecordJob::$ran);
    }

    public function testFakes(): void
    {
        Mail::fake();
        Bus::fake();
        Queue::fake();
        Mail::raw('canary body', fn ($m) => $m->to('canary@example.test'));
        Bus::dispatchSync(new RecordJob('canary-fake'));
        Queue::push(new QueuedJob('canary-fake'));
        Mail::assertNothingOutgoing();
        Bus::assertDispatchedSyncTimes(RecordJob::class, 1);
        Queue::assertPushed(QueuedJob::class);
        self::assertSame([], RecordJob::$ran);
    }
}
