<?php

namespace Ryra\Core\Mail;

use Symfony\Component\Mailer\Bridge\Mailtrap\Transport\MailtrapTransportFactory;
use Symfony\Component\Mailer\Bridge\Sendgrid\Transport\SendgridTransportFactory;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\Dsn;
use Ryra\Core\Contracts\Config\Repository;
use Ryra\Core\Macro\Macroable;
use Ryra\Core\Support\Manager;
use Ryra\Core\Log\Log;
use Ryra\Core\Pool\Pool;
use Ryra\Core\Pool\PoolOption;

class MailerFactory extends Manager
{
    use Macroable;

    /** @var array<string, PooledTransport> One pool per mailer, for the whole worker */
    protected array $pools = [];

    public function __construct(protected Repository $config) {}

    public function getDefaultDriver(): string
    {
        return $this->config->get('mail.default');
    }

    protected function getConfigDriver(string $driver): array
    {
        return $this->config->get("mail.mailers.$driver")
            ?? throw new \InvalidArgumentException("Mailer [$driver] is not configured.");
    }

    public function createSmtpDriver(bool $returnMailer = true): Mailer|TransportInterface
    {
        $config = $this->getConfigDriver('smtp');
        $dsn = new Dsn(
            $config['scheme'],
            $config['host'],
            $config['username'] ?? null,
            $config['password'] ?? null,
            isset($config['port']) ? (int) $config['port'] : null,
        );
        $create = static fn () => (new EsmtpTransportFactory(logger: Log::get()))->create($dsn);

        if (!isset($config['pool'])) {
            return $this->getMailerOrTransport($create(), $returnMailer);
        }

        $option = PoolOption::fromArray($config['pool']);

        // A connection idle for longer than max_idle_time is checked with NOOP before it sends.
        $this->pools['smtp'] ??= new PooledTransport(
            new Pool(new ConnectionFactory(static fn () => $create()->setPingThreshold((int) $option->getMaxIdleTime())), $option),
            'smtp',
        );

        return $this->getMailerOrTransport($this->pools['smtp'], $returnMailer);
    }

    public function createMailtrapDriver(bool $returnMailer = true): Mailer|TransportInterface
    {
        $config = $this->getConfigDriver('mailtrap');
        $dsn = new Dsn($config['scheme'], $config['host'] ?? 'default', $config['key']);
        $transport = (new MailtrapTransportFactory(logger: Log::get()))->create($dsn);
        return $this->getMailerOrTransport($transport, $returnMailer);
    }

    public function createSendgridDriver(bool $returnMailer = true)
    {
        $config = $this->getConfigDriver('sendgrid');
        $dsn = new Dsn($config['scheme'], 'default', $config['key']);
        $transport = (new SendgridTransportFactory(logger: Log::get()))->create($dsn);
        return $this->getMailerOrTransport($transport, $returnMailer);
    }

    protected function getMailerOrTransport(TransportInterface $transport, bool $returnMailer = true): Mailer|TransportInterface
    {
        if ($returnMailer) {
            return new Mailer($transport); 
        }

        return $transport;
    }

    public function createRoundrobinDriver(): Mailer
    {
        $drivers = $this->getConfigDriver('roundrobin');
        $transports = array_map(function ($driver) {
            return $this->driver($driver, [false]);
        }, $drivers);

        $transport = new RoundRobinTransport($transports);
        return $this->getMailerOrTransport($transport);
    }
}