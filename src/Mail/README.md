# Component Mail

Send email through SMTP, Mailtrap or SendGrid, or spread it over several of them, on top of
[Symfony Mailer](https://symfony.com/doc/current/mailer.html). Build a message with fluent
methods, or describe it once as a `Mailable` class and send it anywhere.

| Service | Facade | Role |
|---|---|---|
| `mailer_factory` | — | Builds a mailer for a configured transport (`MailerFactory`) |
| `mailer` | `Mail` | A new `Mailer` for the default transport on every resolve |

Register `MailServiceProvider`. Logging goes through the `log` service, so `LogServiceProvider`
must be registered as well.

## Configuration

`config/mail.php`:

```php
return [
    'default' => env('MAIL_MAILER', 'smtp'),

    // Used when neither the mailer nor the mailable sets a sender.
    'from' => [
        'address' => env('MAIL_FROM_ADDRESS'),
        'name'    => env('MAIL_FROM_NAME', ''),
    ],

    'mailers' => [
        'smtp' => [
            // 'smtps' for implicit TLS (port 465), 'smtp' for STARTTLS or plain (587, 25, 2525).
            'scheme'   => env('MAIL_SCHEME', 'smtps'),
            'host'     => env('MAIL_HOST'),
            'port'     => env('MAIL_PORT', 465),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),

            // Optional: keep logged-in connections open (see "Connection pool").
            'pool' => [
                'min_connections' => 0,
                'max_connections' => 4,
                'wait_timeout'    => 10.0,
                'max_idle_time'   => 60.0,
            ],
        ],

        'mailtrap' => [
            'scheme' => 'mailtrap+api',
            'key'    => env('MAILTRAP_API_TOKEN'),
        ],

        'sendgrid' => [
            'scheme' => 'sendgrid+api',
            'key'    => env('SENDGRID_API_KEY'),
        ],

        // Names of other mailers: each message goes to the next one, and on to another if it fails.
        'roundrobin' => ['smtp', 'sendgrid'],
    ],
];
```

`port`, `username` and `password` are optional. Asking for a mailer that has no entry under
`mailers` throws `InvalidArgumentException: Mailer [name] is not configured.`

## Sending with fluent methods

Every method of `Symfony\Component\Mime\Email` can be called on the mailer. Setters chain,
getters return their value.

```php
use Ryra\Core\Mail\Facade\Mail;

Mail::to('an@example.com')
    ->cc('boss@example.com')
    ->subject('Your invoice')
    ->text('Hello An, your invoice is attached.')
    ->attachFromPath(storage_path('invoices/42.pdf'))
    ->send();

// HTML from a Twig template
Mail::to('an@example.com')->subject('Welcome')->view('mail/welcome.twig', ['name' => 'An'])->send();

// Another configured mailer
Mail::driver('sendgrid')->to('an@example.com')->subject('Hi')->text('...')->send();
```

`send()` hands the message to the transport and the mailer starts a new, empty one. A mailer
injected once (`MailerInterface`) can therefore send many messages without the second one
keeping the subject, body or recipients of the first.

## Mailable classes

```php
use Ryra\Core\Mail\Mailable;
use Ryra\Core\Mail\Mailables\{Address, Attachment, ContentInterface, Envelope, Headers, View};

class InvoiceMail extends Mailable
{
    public function __construct(private Invoice $invoice) {}

    public function content(): ContentInterface
    {
        return new View('mail/invoice.twig', ['invoice' => $this->invoice]);
    }

    public function envelope(): ?Envelope
    {
        return new Envelope(
            from: new Address('billing@example.com', 'Billing'),
            to: [$this->invoice->email],
            subject: "Invoice #{$this->invoice->id}",
        );
    }

    public function attachments(): ?array
    {
        return [
            Attachment::fromStorage("invoices/{$this->invoice->id}.pdf")->as('invoice.pdf'),
        ];
    }

    public function headers(): ?Headers
    {
        return new Headers(text: ['X-Invoice' => (string) $this->invoice->id]);
    }
}

Mail::send(new InvoiceMail($invoice));

// Send to someone else: what is set on the mailer wins over the envelope.
Mail::to('accountant@example.com')->send(new InvoiceMail($invoice));
```

### Content

| Class | Sent as |
|---|---|
| `Text('...')` | Plain text body |
| `Html('<p>...</p>')` | HTML body |
| `Markdown('# ...')` | HTML, converted with league/commonmark |
| `View('mail/x.twig', [...])` | HTML, rendered by the `twig.environment` service |

### Envelope

Addresses are strings or `Address(address, name)`. Every field can also be set with a method:

```php
$envelope = (new Envelope())
    ->from('team@example.com', 'Team')
    ->to('an@example.com')
    ->to('binh@example.com', 'Binh')
    ->cc(['c@example.com', new Address('d@example.com', 'D')])
    ->bcc('audit@example.com')
    ->replyTo('support@example.com')
    ->subject('Hello')
    // Last chance to change the Symfony message before it is sent.
    ->using(fn (\Symfony\Component\Mime\Email $email) => $email->priority(\Symfony\Component\Mime\Email::PRIORITY_HIGH));

$envelope->hasTo('binh@example.com', 'Binh'); // true
$envelope->isFrom('team@example.com');       // true
```

Who wins, field by field: what was set on the mailer, then the envelope, then `mail.from` for
the sender.

### Attachments

```php
Attachment::fromPath('/srv/files/report.pdf');
Attachment::fromStorage('exports/users.csv')->as('users.csv');       // under storage/
Attachment::fromData(fn () => $pdf->render(), 'invoice.pdf')->withMime('application/pdf');
```

The MIME type is guessed from the file when `withMime()` is not given.

### Headers

```php
new Headers(
    messageId: 'invoice-42@example.com',          // without the < >
    references: ['thread-1@example.com'],
    text: ['X-Campaign' => 'spring'],
);
```

## Sending later

```php
// Sent when the current coroutine ends (for a request: when its handler has finished).
Mail::to('an@example.com')->subject('Thanks')->text('...')->defer();
Mail::defer(new InvoiceMail($invoice));
```

The message is taken when `defer()` is called, so the same mailer can build the next one at once.
A failure while sending a deferred message is not seen by the code that called `defer()`.

`queue()` is not implemented yet and throws `LogicException`: use `send()` or `defer()`.

## Under Swoole

Symfony's SMTP transport uses PHP streams, which `SWOOLE_HOOK_ALL` turns non-blocking:
several coroutines can send at the same time without holding the worker. Each `Mail::...` call
resolves a new mailer, so concurrent requests never share a message.

## Connection pool

Without `pool`, every message opens its own connection: TCP, TLS and login, often a few hundred
milliseconds before the first byte of the message. With `pool` under the `smtp` mailer, each
worker keeps up to `max_connections` logged-in connections and every message borrows one:

- A connection is used by one coroutine at a time; others wait up to `wait_timeout` seconds,
  then get `RuntimeException: Connection pool exhausted...`.
- A connection idle for longer than `max_idle_time` is checked with `NOOP` before it sends,
  and opened again if the server has closed it meanwhile.
- After a refused message (for example `550` for an unknown recipient) the session is reset
  with `RSET` and the connection is kept. After a broken connection, it is opened again on
  the next message.
- `min_connections` connections are created at once but only connect on their first
  message.

Keep `max_connections` below the number of sessions the SMTP provider allows per account.
Only the `smtp` mailer is pooled: Mailtrap and SendGrid send over HTTP.

## Changes from the previous version

The old code had bugs that changed how it was used:

- **A mailable with addresses in its envelope failed** with a `TypeError`. It works now.
- **`Envelope::from('a@x')` without a name failed.** It works now.
- **`Headers(messageId: ...)` failed** with a Symfony `LogicException`. It works now.
- **The sender in the envelope used to be ignored** whenever `mail.from` was configured.
  Now the envelope wins over `mail.from`.
- **A mailer kept the previous message after `send()`.** The next message sent by the same
  mailer inherited its subject, body and attachments. Each send now starts a new message.
- **Getters went through `__call` and returned the mailer.** For example `Mail::subject('x')->getSubject()`
  gave back the mailer. They now return the value.
- **`queue()` did nothing**, so the mail was silently lost. It now throws `LogicException`.
- **The SMTP `port` setting was ignored** (only the scheme's default port was used). It is used now.
- **Mailtrap needs `key`** (the API token). Without it the Mailtrap mailer could not be built.
- **The attachment property `$mime` was spelled `$mine`.** Code that only calls `withMime()` is not affected.
- **New: `pool` for the smtp mailer** (see "Connection pool"). Without it nothing changes.
