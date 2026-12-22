<?php

namespace Ryra\Core\Mail\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Config\Repository;
use Ryra\Core\Log\Logger;
use Ryra\Core\Mail\Facade\Mail;
use Ryra\Core\Mail\Mailable;
use Ryra\Core\Mail\MailerFactory;
use Ryra\Core\Mail\MailerInterface;
use Ryra\Core\Mail\Mailer;
use Ryra\Core\Mail\MailServiceProvider;
use Ryra\Core\Mail\Mailables\Address;
use Ryra\Core\Mail\Mailables\Attachment;
use Ryra\Core\Mail\Mailables\ContentInterface;
use Ryra\Core\Mail\Mailables\Envelope;
use Ryra\Core\Mail\Mailables\Headers;
use Ryra\Core\Mail\Mailables\Html;
use Ryra\Core\Mail\Mailables\Markdown;
use Ryra\Core\Mail\Mailables\Text;
use Ryra\Core\Mail\Mailables\View;
use Symfony\Component\Mailer\Envelope as SymfonyEnvelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class MailTest extends TestCase
{
    private mixed $previousApp;

    private App $app;

    private Repository $config;

    protected function setUp(): void
    {
        $instance          = new \ReflectionProperty(App::class, 'instance');
        $this->previousApp = $instance->getValue();
        $instance->setValue(null, null);

        $this->app = App::getInstance();
        $this->config(['from' => ['address' => 'app@example.com', 'name' => 'App']]);
        $this->bind('log', new class {
            public function get(string $name = 'ryra', string $group = 'default'): Logger
            {
                return new Logger($name);
            }
        });
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(App::class, 'instance'))->setValue(null, $this->previousApp);
    }

    private function bind(string $id, mixed $value): void
    {
        unset($this->app[$id]);
        $this->app->singleton($id, static fn () => $value);
    }

    private function config(array $mail): void
    {
        $this->config = new Repository();
        $this->config->set('mail', $mail);
        $this->bind('config', $this->config);
    }

    private function transport(): TransportInterface
    {
        return new class implements TransportInterface {
            /** @var list<Email> */
            public array $sent = [];

            public function send(RawMessage $message, ?SymfonyEnvelope $envelope = null): ?SentMessage
            {
                $this->sent[] = $message;

                return new SentMessage($message, $envelope ?? SymfonyEnvelope::create($message));
            }

            public function __toString(): string
            {
                return 'capture://';
            }
        };
    }

    private function mailable(
        ContentInterface $content,
        ?Envelope $envelope = null,
        ?Headers $headers = null,
        ?array $attachments = null,
    ): Mailable {
        return new class ($content, $envelope, $headers, $attachments) extends Mailable {
            public function __construct(
                private ContentInterface $body,
                private ?Envelope $env,
                private ?Headers $hdr,
                private ?array $files,
            ) {}

            public function content(): ContentInterface
            {
                return $this->body;
            }

            public function envelope(): ?Envelope
            {
                return $this->env;
            }

            public function headers(): ?Headers
            {
                return $this->hdr;
            }

            public function attachments(): ?array
            {
                return $this->files;
            }
        };
    }

    /**
     * @return list<string>
     */
    private static function addresses(array $addresses): array
    {
        return array_map(static fn ($a) => $a->toString(), $addresses);
    }

    // ==================== Fluent ====================

    public function test_the_fluent_methods_build_and_send_the_message(): void
    {
        $transport = $this->transport();

        (new Mailer($transport))->to('a@example.com')->cc('c@example.com')->subject('Hi')->text('Hello')->send();

        $email = $transport->sent[0];
        $this->assertSame(['a@example.com'], self::addresses($email->getTo()));
        $this->assertSame(['c@example.com'], self::addresses($email->getCc()));
        $this->assertSame('Hi', $email->getSubject());
        $this->assertSame('Hello', $email->getTextBody());
        $this->assertSame(['"App" <app@example.com>'], self::addresses($email->getFrom()));
    }

    public function test_getters_return_their_value(): void
    {
        $mailer = (new Mailer($this->transport()))->subject('Hi');

        $this->assertSame('Hi', $mailer->getSubject());
        $this->assertSame([], $mailer->getTo());
    }

    public function test_each_send_starts_a_new_message(): void
    {
        $transport = $this->transport();
        $mailer    = new Mailer($transport);

        $mailer->to('a@example.com')->subject('One')->text('1')->send();
        $mailer->to('b@example.com')->text('2')->send();

        $this->assertSame(['b@example.com'], self::addresses($transport->sent[1]->getTo()));
        $this->assertNull($transport->sent[1]->getSubject());
    }

    public function test_one_mailer_sends_many_mailables_without_mixing_them(): void
    {
        $transport = $this->transport();
        $mailer    = new Mailer($transport);

        $mailer->send($this->mailable(new Text('1'), new Envelope(to: ['a@example.com'], subject: 'One')));
        $mailer->send($this->mailable(new Text('2'), new Envelope(to: ['b@example.com'], subject: 'Two')));

        $this->assertSame(['b@example.com'], self::addresses($transport->sent[1]->getTo()));
        $this->assertSame('Two', $transport->sent[1]->getSubject());
    }

    public function test_without_any_sender_symfony_refuses_the_message(): void
    {
        $this->config([]);

        $this->expectException(\Symfony\Component\Mime\Exception\LogicException::class);
        $this->expectExceptionMessage('An email must have a "From" or a "Sender" header.');

        (new Mailer($this->transport()))->to('a@example.com')->text('x')->send();
    }

    public function test_view_renders_twig(): void
    {
        $this->bind('twig.environment', new class {
            public function render(string $path, array $params): string
            {
                return "<p>$path:{$params['name']}</p>";
            }
        });
        $transport = $this->transport();

        (new Mailer($transport))->to('a@example.com')->view('mail.twig', ['name' => 'An'])->send();

        $this->assertSame('<p>mail.twig:An</p>', $transport->sent[0]->getHtmlBody());
    }

    public function test_defer_sends_what_was_built_when_the_coroutine_ends(): void
    {
        $transport = $this->transport();
        $mailer    = new Mailer($transport);
        $during    = null;

        \Swoole\Coroutine\run(function () use ($mailer, $transport, &$during) {
            \Swoole\Coroutine::create(function () use ($mailer, $transport, &$during) {
                $mailer->to('a@example.com')->text('1')->defer();
                $mailer->to('b@example.com')->text('2')->defer();
                $during = count($transport->sent);
            });
        });

        $this->assertSame(0, $during);
        // Deferred calls run last-in first-out.
        $this->assertSame(['b@example.com'], self::addresses($transport->sent[0]->getTo()));
        $this->assertSame(['a@example.com'], self::addresses($transport->sent[1]->getTo()));
    }

    public function test_defer_with_a_mailable(): void
    {
        $transport = $this->transport();

        \Swoole\Coroutine\run(function () use ($transport) {
            (new Mailer($transport))->defer($this->mailable(new Text('x'), new Envelope(to: ['a@example.com'])));
        });

        $this->assertSame(['a@example.com'], self::addresses($transport->sent[0]->getTo()));
    }

    public function test_queue_is_refused_instead_of_dropping_the_mail(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Queued mail is not supported yet: use send() or defer().');

        (new Mailer($this->transport()))->queue();
    }

    public function test_the_transport_is_exposed(): void
    {
        $transport = $this->transport();

        $this->assertSame($transport, (new Mailer($transport))->getSymfonyTransport());
    }

    // ==================== Mailable ====================

    public function test_a_mailable_fills_the_message_from_its_envelope(): void
    {
        $transport = $this->transport();
        $seen      = null;
        $envelope  = new Envelope(
            from: new Address('team@example.com', 'Team'),
            to: ['a@example.com', new Address('b@example.com', 'B')],
            cc: ['c@example.com'],
            bcc: ['d@example.com'],
            replyTo: ['r@example.com'],
            subject: 'Welcome',
            using: function (Email $email) use (&$seen) {
                $seen = $email->getSubject();
                $email->priority(Email::PRIORITY_HIGH);
            },
        );

        (new Mailer($transport))->send($this->mailable(new Html('<b>Hi</b>'), $envelope));

        $email = $transport->sent[0];
        $this->assertSame(['"Team" <team@example.com>'], self::addresses($email->getFrom()));
        $this->assertSame(['a@example.com', '"B" <b@example.com>'], self::addresses($email->getTo()));
        $this->assertSame(['c@example.com'], self::addresses($email->getCc()));
        $this->assertSame(['d@example.com'], self::addresses($email->getBcc()));
        $this->assertSame(['r@example.com'], self::addresses($email->getReplyTo()));
        $this->assertSame('Welcome', $email->getSubject());
        $this->assertSame('<b>Hi</b>', $email->getHtmlBody());
        $this->assertNull($email->getTextBody());
        $this->assertSame('Welcome', $seen);
        $this->assertSame(Email::PRIORITY_HIGH, $email->getPriority());
    }

    public function test_what_is_set_on_the_mailer_wins_over_the_envelope(): void
    {
        $transport = $this->transport();
        $envelope  = new Envelope(
            from: 'team@example.com',
            to: ['a@example.com'],
            cc: ['c@example.com'],
            bcc: ['d@example.com'],
            replyTo: ['r@example.com'],
            subject: 'Envelope',
        );

        (new Mailer($transport))
            ->from('me@example.com')->to('x@example.com')->cc('y@example.com')->bcc('z@example.com')
            ->replyTo('w@example.com')->subject('Mine')
            ->send($this->mailable(new Text('x'), $envelope));

        $email = $transport->sent[0];
        $this->assertSame(['me@example.com'], self::addresses($email->getFrom()));
        $this->assertSame(['x@example.com'], self::addresses($email->getTo()));
        $this->assertSame(['y@example.com'], self::addresses($email->getCc()));
        $this->assertSame(['z@example.com'], self::addresses($email->getBcc()));
        $this->assertSame(['w@example.com'], self::addresses($email->getReplyTo()));
        $this->assertSame('Mine', $email->getSubject());
    }

    public function test_an_envelope_without_a_sender_uses_the_configured_one(): void
    {
        $transport = $this->transport();

        (new Mailer($transport))->send($this->mailable(new Text('x'), new Envelope(to: ['a@example.com'])));

        $this->assertSame(['"App" <app@example.com>'], self::addresses($transport->sent[0]->getFrom()));
        $this->assertNull($transport->sent[0]->getSubject());
    }

    public function test_a_mailable_without_envelope_headers_or_attachments(): void
    {
        $transport = $this->transport();
        $mailable  = new class extends Mailable {
            public function content(): ContentInterface
            {
                return new Text('plain');
            }
        };

        (new Mailer($transport))->to('a@example.com')->send($mailable);

        $this->assertSame('plain', $transport->sent[0]->getTextBody());
        $this->assertSame([], $transport->sent[0]->getAttachments());
    }

    public function test_content_that_is_neither_text_nor_html_is_ignored(): void
    {
        $transport = $this->transport();
        $content   = new class implements ContentInterface {
            public function __toString(): string
            {
                return 'other';
            }
        };

        (new Mailer($transport))->to('a@example.com')->text('kept')->send($this->mailable($content));

        $this->assertSame('kept', $transport->sent[0]->getTextBody());
    }

    public function test_markdown_and_view_content_are_html(): void
    {
        $this->bind('twig.environment', new class {
            public function render(string $path, array $variables): string
            {
                return "view:$path:" . implode(',', $variables);
            }
        });
        $transport = $this->transport();
        $mailer    = new Mailer($transport);

        $mailer->to('a@example.com')->send($this->mailable(new Markdown("# Hi\n\n*there*")));
        $mailer->to('a@example.com')->send($this->mailable(new View('mail/welcome.twig', ['An'])));

        $this->assertSame("<h1>Hi</h1>\n<p><em>there</em></p>\n", $transport->sent[0]->getHtmlBody());
        $this->assertSame('view:mail/welcome.twig:An', $transport->sent[1]->getHtmlBody());
    }

    public function test_headers_are_added(): void
    {
        $transport = $this->transport();
        $headers   = new Headers(
            messageId: 'abc@example.com',
            references: ['ref1@example.com', 'ref2@example.com'],
            text: ['X-Campaign' => 'spring'],
        );

        (new Mailer($transport))->to('a@example.com')->send($this->mailable(new Text('x'), null, $headers));

        $sent = $transport->sent[0]->getHeaders();
        $this->assertSame('<abc@example.com>', $sent->get('Message-ID')->getBodyAsString());
        $this->assertSame('<ref1@example.com> <ref2@example.com>', $sent->get('References')->getBodyAsString());
        $this->assertSame('spring', $sent->get('X-Campaign')->getBodyAsString());
    }

    public function test_empty_headers_add_nothing(): void
    {
        $transport = $this->transport();

        (new Mailer($transport))->to('a@example.com')->send($this->mailable(new Text('x'), null, new Headers()));

        $sent = $transport->sent[0]->getHeaders();
        $this->assertFalse($sent->has('Message-ID'));
        $this->assertFalse($sent->has('References'));
    }

    public function test_attachments_are_added(): void
    {
        $dir = sys_get_temp_dir() . '/ryra-mail-' . uniqid();
        mkdir($dir . '/storage/files', 0777, true);
        file_put_contents($dir . '/a.txt', 'from path');
        file_put_contents($dir . '/storage/files/b.csv', 'from storage');
        (new \ReflectionProperty(App::class, 'basePath'))->setValue($this->app, $dir);
        $transport = $this->transport();

        try {
            (new Mailer($transport))->to('a@example.com')->send($this->mailable(new Text('x'), null, null, [
                Attachment::fromPath($dir . '/a.txt'),
                Attachment::fromStorage('files/b.csv')->as('report.csv'),
                Attachment::fromData(static fn () => '%PDF', 'invoice.pdf')->withMime('application/pdf'),
            ]));

            $parts = $transport->sent[0]->getAttachments();
            $this->assertSame(['a.txt', 'report.csv', 'invoice.pdf'], array_map(static fn ($p) => $p->getFilename(), $parts));
            $this->assertSame(['text/plain', 'text/csv', 'application/pdf'], array_map(static fn ($p) => $p->getContentType(), $parts));
            $this->assertSame(['from path', 'from storage', '%PDF'], array_map(static fn ($p) => $p->getBody(), $parts));
        } finally {
            array_map('unlink', [$dir . '/a.txt', $dir . '/storage/files/b.csv']);
            rmdir($dir . '/storage/files');
            rmdir($dir . '/storage');
            rmdir($dir);
        }
    }

    public function test_a_mailable_has_no_extras_by_default(): void
    {
        $mailable = new class extends Mailable {
            public function content(): ContentInterface
            {
                return new Text('x');
            }
        };

        $this->assertNull($mailable->envelope());
        $this->assertNull($mailable->headers());
        $this->assertNull($mailable->attachments());
    }

    // ==================== Envelope ====================

    public function test_the_envelope_builds_its_addresses(): void
    {
        $envelope = (new Envelope())
            ->from('team@example.com')
            ->to('a@example.com')->to('b@example.com', 'B')->to(['c@example.com', new Address('d@example.com', 'D')])
            ->cc('cc@example.com', 'CC')
            ->bcc(['bcc@example.com'])
            ->replyTo('r@example.com')
            ->subject('S')
            ->using(static fn () => null);

        $this->assertTrue($envelope->isFrom('team@example.com'));
        $this->assertTrue($envelope->isFrom('team@example.com', ''));
        $this->assertFalse($envelope->isFrom('team@example.com', 'Team'));
        $this->assertFalse($envelope->isFrom('other@example.com'));
        $this->assertTrue($envelope->hasTo('a@example.com'));
        $this->assertTrue($envelope->hasTo('b@example.com', 'B'));
        $this->assertFalse($envelope->hasTo('b@example.com', 'X'));
        $this->assertTrue($envelope->hasTo('d@example.com', 'D'));
        $this->assertTrue($envelope->hasTo('c@example.com'));
        $this->assertFalse($envelope->hasTo('cc@example.com'));
        $this->assertTrue($envelope->hasCc('cc@example.com', 'CC'));
        $this->assertTrue($envelope->hasBcc('bcc@example.com'));
        $this->assertTrue($envelope->hasReplyTo('r@example.com'));
        $this->assertTrue($envelope->hasSubject('S'));
        $this->assertFalse($envelope->hasSubject('T'));
        $this->assertCount(1, $envelope->using);
        $this->assertCount(4, $envelope->to);
    }

    public function test_the_envelope_accepts_a_sender_with_a_name(): void
    {
        $envelope = (new Envelope())->from('team@example.com', 'Team');

        $this->assertTrue($envelope->isFrom('team@example.com', 'Team'));
        $this->assertTrue((new Envelope(from: new Address('x@example.com', 'X')))->isFrom('x@example.com', 'X'));
    }

    public function test_an_envelope_without_a_sender_is_from_no_one(): void
    {
        $this->assertFalse((new Envelope())->isFrom('a@example.com'));
        $this->assertSame([], (new Envelope())->using);
    }

    // ==================== Factory ====================

    private function factory(array $mailers, string $default = 'smtp'): MailerFactory
    {
        $this->config(['default' => $default, 'from' => ['address' => 'app@example.com'], 'mailers' => $mailers]);

        return new MailerFactory($this->config);
    }

    public function test_smtp_uses_the_configured_port(): void
    {
        $factory = $this->factory(['smtp' => ['scheme' => 'smtp', 'host' => 'mail.example.com', 'port' => 2525, 'username' => 'u', 'password' => 'p']]);

        $mailer = $factory->driver();

        $this->assertInstanceOf(Mailer::class, $mailer);
        $this->assertSame('smtp://mail.example.com:2525', (string) $mailer->getSymfonyTransport());
        $this->assertSame('u', $mailer->getSymfonyTransport()->getUsername());
        $this->assertSame('p', $mailer->getSymfonyTransport()->getPassword());
    }

    public function test_smtp_without_port_or_login(): void
    {
        $factory = $this->factory(['smtp' => ['scheme' => 'smtps', 'host' => 'mail.example.com']]);

        $transport = $factory->driver('smtp')->getSymfonyTransport();

        $this->assertSame('smtps://mail.example.com', (string) $transport);
        $this->assertSame('', $transport->getUsername());
    }

    public function test_api_mailers(): void
    {
        $factory = $this->factory([
            'mailtrap' => ['scheme' => 'mailtrap+api', 'key' => 'token'],
            'sendgrid' => ['scheme' => 'sendgrid+api', 'key' => 'SG.key'],
        ]);

        $this->assertStringStartsWith('mailtrap+api://', (string) $factory->driver('mailtrap')->getSymfonyTransport());
        $this->assertStringStartsWith('sendgrid+api://', (string) $factory->driver('sendgrid')->getSymfonyTransport());
    }

    public function test_round_robin_spreads_over_the_listed_mailers(): void
    {
        $factory = $this->factory([
            'smtp'       => ['scheme' => 'smtp', 'host' => 'one.example.com', 'port' => 2525],
            'sendgrid'   => ['scheme' => 'sendgrid+api', 'key' => 'SG.key'],
            'roundrobin' => ['smtp', 'sendgrid'],
        ], 'roundrobin');

        $transport = $factory->driver()->getSymfonyTransport();

        $this->assertInstanceOf(RoundRobinTransport::class, $transport);
        $this->assertStringContainsString('smtp://one.example.com:2525', (string) $transport);
        $this->assertStringContainsString('sendgrid+api://', (string) $transport);
    }

    public function test_a_mailer_that_is_not_configured(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Mailer [smtp] is not configured.');

        $this->factory([])->driver();
    }

    public function test_the_transport_alone(): void
    {
        $factory = $this->factory(['smtp' => ['scheme' => 'smtp', 'host' => 'mail.example.com', 'port' => 25]]);

        $this->assertInstanceOf(TransportInterface::class, $factory->createSmtpDriver(false));
    }

    // ==================== Pool ====================

    /**
     * Run $test in a coroutine against a fake SMTP server, with the smtp mailer pointing to it.
     */
    private function withServer(?array $pool, \Closure $test): void
    {
        $error = null;

        \Swoole\Coroutine\run(function () use ($pool, $test, &$error) {
            $server = new FakeSmtpServer();
            $config = ['scheme' => 'smtp', 'host' => '127.0.0.1', 'port' => $server->port];
            if ($pool !== null) {
                $config['pool'] = $pool;
            }

            try {
                $test($this->factory(['smtp' => $config]), $server);
            } catch (\Throwable $e) {
                // Thrown out of a coroutine, it would end the PHPUnit process.
                $error = $e;
            } finally {
                $server->stop();
            }
        });

        if ($error !== null) {
            throw $error;
        }
    }

    private function sendTo(MailerFactory $factory, string $to, string $subject = 'Hi'): void
    {
        $factory->driver()->to($to)->subject($subject)->text('body')->send();
    }

    public function test_without_a_pool_every_message_opens_a_connection(): void
    {
        $this->withServer(null, function (MailerFactory $factory, FakeSmtpServer $server) {
            for ($i = 0; $i < 3; $i++) {
                $this->sendTo($factory, 'a@example.com');
            }

            $this->assertSame(3, $server->connections);
            $this->assertCount(3, $server->messages);
        });
    }

    public function test_a_pool_sends_many_messages_over_one_connection(): void
    {
        $this->withServer(['min_connections' => 0, 'max_connections' => 2], function (MailerFactory $factory, FakeSmtpServer $server) {
            for ($i = 1; $i <= 5; $i++) {
                $this->sendTo($factory, "u$i@example.com", "Message $i");
            }

            $this->assertSame(1, $server->connections);
            $this->assertCount(5, $server->messages);
            $this->assertStringContainsString('Subject: Message 5', $server->messages[4]);
            $this->assertStringContainsString('To: u5@example.com', $server->messages[4]);
            $this->assertSame('pool(smtp)', (string) $factory->driver()->getSymfonyTransport());
            $this->assertSame($factory->driver()->getSymfonyTransport(), $factory->createSmtpDriver(false));
        });
    }

    public function test_concurrent_messages_never_share_a_connection_and_stay_within_the_pool(): void
    {
        $this->withServer(['min_connections' => 0, 'max_connections' => 3], function (MailerFactory $factory, FakeSmtpServer $server) {
            $group = new \Swoole\Coroutine\WaitGroup();
            for ($i = 1; $i <= 12; $i++) {
                $group->add();
                \Swoole\Coroutine::create(function () use ($factory, $group, $i) {
                    try {
                        $this->sendTo($factory, "u$i@example.com", "Message $i");
                    } finally {
                        $group->done();
                    }
                });
            }
            $group->wait();

            $this->assertCount(12, $server->messages);
            $this->assertLessThanOrEqual(3, $server->connections);
            $subjects = array_map(static fn ($m) => preg_match('/^Subject: (.+)$/m', $m, $match) ? trim($match[1]) : '', $server->messages);
            sort($subjects, SORT_NATURAL);
            $this->assertSame(array_map(static fn ($i) => "Message $i", range(1, 12)), $subjects);
        });
    }

    public function test_an_idle_connection_closed_by_the_server_is_replaced(): void
    {
        $this->withServer(['min_connections' => 0, 'max_idle_time' => 0], function (MailerFactory $factory, FakeSmtpServer $server) {
            $server->closeAfterMessage = true;
            $this->sendTo($factory, 'a@example.com');
            \Swoole\Coroutine::sleep(1.1);

            $this->sendTo($factory, 'b@example.com');

            $this->assertSame(2, $server->connections);
            $this->assertCount(2, $server->messages);
        });
    }

    public function test_an_idle_connection_that_still_answers_is_kept(): void
    {
        $this->withServer(['min_connections' => 0, 'max_idle_time' => 0], function (MailerFactory $factory, FakeSmtpServer $server) {
            $this->sendTo($factory, 'a@example.com');
            \Swoole\Coroutine::sleep(1.1);

            $this->sendTo($factory, 'b@example.com');

            $this->assertSame(1, $server->connections);
            $this->assertContains('NOOP', $server->commands);
        });
    }

    public function test_a_refused_message_leaves_the_connection_usable(): void
    {
        $this->withServer(['min_connections' => 0], function (MailerFactory $factory, FakeSmtpServer $server) {
            $server->refuse = ['nobody@example.com'];

            try {
                $this->sendTo($factory, 'nobody@example.com');
                $this->fail('The server refused the recipient.');
            } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
                $this->assertStringContainsString('550', $e->getMessage());
            }
            $this->sendTo($factory, 'a@example.com');

            $this->assertSame(1, $server->connections);
            $this->assertCount(1, $server->messages);
            $this->assertContains('RSET', $server->commands);
        });
    }

    public function test_closing_the_pool_ends_the_sessions(): void
    {
        $this->withServer(['min_connections' => 0], function (MailerFactory $factory, FakeSmtpServer $server) {
            $this->sendTo($factory, 'a@example.com');

            $factory->driver()->getSymfonyTransport()->getPool()->close();

            $this->assertSame('QUIT', end($server->commands));
        });
    }

    public function test_the_connection_factory_tracks_use(): void
    {
        $this->withServer(null, function (MailerFactory $factory, FakeSmtpServer $server) {
            $connections = new \Ryra\Core\Mail\ConnectionFactory(static fn () => $factory->createSmtpDriver(false));
            $transport   = $connections->create();

            $this->assertEqualsWithDelta(time(), $connections->getLastQueryTime($transport), 1);
            $this->assertSame(0, $connections->getLastQueryTime(new \Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport()));
            // Never connected: it connects on its first message.
            $this->assertTrue($connections->ping($transport));

            (new Mailer($transport))->to('a@example.com')->text('x')->send();
            $connections->destroy($transport);
            $this->assertSame('QUIT', end($server->commands));
        });
    }

    // ==================== Provider and facade ====================

    public function test_the_provider_and_the_facade(): void
    {
        $this->factory(['smtp' => ['scheme' => 'smtp', 'host' => 'mail.example.com', 'port' => 25], 'sendgrid' => ['scheme' => 'sendgrid+api', 'key' => 'k']]);
        unset($this->app['mailer_factory'], $this->app['mailer']);
        (new MailServiceProvider($this->app))->register();

        $this->assertInstanceOf(Mailer::class, $this->app->get(MailerInterface::class));
        $this->assertNotSame($this->app->get('mailer'), $this->app->get('mailer'));
        $this->assertSame('Hi', Mail::subject('Hi')->getSubject());
        $this->assertStringStartsWith('sendgrid+api://', (string) Mail::driver('sendgrid')->getSymfonyTransport());
    }

    // ==================== Real server ====================

    public function test_a_real_smtp_server(): void
    {
        $host = getenv('MAIL_TEST_HOST');
        if (!$host) {
            $this->markTestSkipped('Set MAIL_TEST_HOST, MAIL_TEST_PORT, MAIL_TEST_USERNAME and MAIL_TEST_PASSWORD to send through a real server.');
        }

        $user    = (string) getenv('MAIL_TEST_USERNAME');
        $factory = $this->factory(['smtp' => [
            'scheme'   => (int) getenv('MAIL_TEST_PORT') === 465 ? 'smtps' : 'smtp',
            'host'     => $host,
            'port'     => (int) getenv('MAIL_TEST_PORT'),
            'username' => $user,
            'password' => (string) getenv('MAIL_TEST_PASSWORD'),
        ]]);
        $this->config->set('mail.from', ['address' => $user, 'name' => 'Ryra test']);

        $factory->driver()->send($this->mailable(
            new Markdown("# Ryra mail test\n\nSent by `MailTest`."),
            new Envelope(to: [$user], subject: 'Ryra mail test ' . date('c')),
            new Headers(text: ['X-Ryra-Test' => '1']),
            [Attachment::fromData(static fn () => "a,b\n1,2\n", 'test.csv')->withMime('text/csv')],
        ));

        $this->addToAssertionCount(1);
    }
}
