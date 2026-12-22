<?php

namespace Ryra\Core\Mail;

use LogicException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Ryra\Core\App;
use Ryra\Core\Coroutine\Coroutine;
use Ryra\Core\Mail\Mailables\Address as MailAddress;
use Ryra\Core\Mail\Mailables\Text;
use Ryra\Core\Mail\Mailables\Html;

class Mailer implements MailerInterface
{
    /**
     * The message built with the fluent methods; a send starts a new one.
     */
    protected Email $email;

    public function __construct(protected TransportInterface $transport)
    {
        $this->email = new Email();
    }

    public function send(?Mailable $mail = null): void
    {
        $this->transport->send($this->build($this->take(), $mail));
    }

    public function getSymfonyTransport()
    {
        return $this->transport;
    }

    /**
     * Send when the current coroutine ends.
     */
    public function defer(?Mailable $mail = null): void
    {
        $email = $this->take();

        Coroutine::defer(fn () => $this->transport->send($this->build($email, $mail)));
    }

    public function queue(?Mailable $mail = null): void
    {
        throw new LogicException('Queued mail is not supported yet: use send() or defer().');
    }

    public function view(string $path, array $params = []): static
    {
        $this->email->html(App::service('twig.environment')->render($path, $params));

        return $this;
    }

    /**
     * Pass the call to the Symfony message: setters chain on the mailer, getters return their value.
     */
    public function __call(string $name, array $arguments): mixed
    {
        $result = $this->email->$name(...$arguments);

        return $result === $this->email ? $this : $result;
    }

    /**
     * Hand over the message built so far, so the next one starts empty.
     */
    protected function take(): Email
    {
        $email       = $this->email;
        $this->email = new Email();

        return $email;
    }

    /**
     * What was set on the mailer wins over the mailable, and the mailable over the configured sender.
     */
    protected function build(Email $email, ?Mailable $mail): Email
    {
        if ($mail) {
            $content = $mail->content();
            if ($content instanceof Html) {
                $email->html((string) $content);
            } elseif ($content instanceof Text) {
                $email->text((string) $content);
            }

            $envelope = $mail->envelope();
            if (!is_null($envelope)) {
                if (empty($email->getSubject()) && !empty($envelope->subject)) {
                    $email->subject($envelope->subject);
                }

                if (empty($email->getFrom()) && $envelope->from instanceof MailAddress) {
                    $email->from($this->address($envelope->from));
                }

                foreach (['to', 'cc', 'bcc', 'replyTo'] as $field) {
                    if (empty($email->{'get' . ucfirst($field)}()) && !empty($envelope->$field)) {
                        $email->$field(...array_map($this->address(...), $envelope->$field));
                    }
                }

                foreach ($envelope->using as $callback) {
                    $callback($email);
                }
            }

            foreach ($mail->attachments() ?? [] as $attachment) {
                $email->addPart(new DataPart($attachment->resource, $attachment->name, $attachment->mime));
            }

            $headers = $mail->headers();
            if (!is_null($headers)) {
                $mailHeaders = $email->getHeaders();
                if (!empty($headers->messageId)) {
                    $mailHeaders->addIdHeader('Message-ID', $headers->messageId);
                }

                if (!empty($headers->references)) {
                    $mailHeaders->addIdHeader('References', $headers->references);
                }

                foreach ($headers->text as $key => $value) {
                    $mailHeaders->addTextHeader($key, $value);
                }
            }
        }

        $from = config('mail.from.address');
        if (empty($email->getFrom()) && !empty($from)) {
            $email->from(new Address($from, (string) config('mail.from.name', '')));
        }

        return $email;
    }

    protected function address(MailAddress $address): Address
    {
        return new Address($address->address, $address->name);
    }
}
