# Send email

Mail uses [Symfony Mailer](https://symfony.com/doc/current/mailer.html) below. Supports SMTP, SendGrid and Mailtrap.

## 1. Configuration

File [config/mail.php](../../config/mail.php):

```dotenv
MAIL_MAILER=smtp               # smtp | sendgrid | mailtrap | roundrobin
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=you@gmail.com
MAIL_PASSWORD=app-password
MAIL_FROM_ADDRESS=noreply@example.com
MAIL_FROM_NAME="Ryra Shop"

# When using SendGrid
MAIL_SEND_GRID_API_KEY=
```

`MAIL_FROM_ADDRESS` and `MAIL_FROM_NAME` are the default senders of all mail.

Driver `roundrobin` is sent alternately via mailers listed in `mailers.roundrobin`. When one mailer fails, it automatically switches to the next mailer.

## 2. Send quickly

```php
use Ryra\Core\Mail\Facade\Mail;

Mail::to('an@example.com')
    ->subject('Welcome')
    ->html('<h1>Hello An</h1>')
    ->send();

// Plain text content
Mail::to('an@example.com')->subject('OTP')->text('Your code: 123456')->send();

// Content from Twig view
Mail::to('an@example.com')
    ->subject('Welcome')
    ->view('@user/mails/welcome.twig', ['name' => 'An'])
    ->send();
```

Functions to set receiver/sender (serial callable):

```php
Mail::from('sales@example.com')                // override default sender
    ->to('an@example.com', 'binh@example.com') // many recipients
    ->cc('ke-toan@example.com')
    ->bcc('log@example.com')
    ->replyTo('support@example.com')
    ->subject('...')
    ->html('...')
    ->send();
```

To include a display name, transmit `Symfony\Component\Mime\Address`:

```php
use Symfony\Component\Mime\Address;

Mail::to(new Address('an@example.com', 'Nguyen An'))->subject('...')->html('...')->send();
```

## 3. Class Mailable

For reusable mail, create a Mailable class:

```bash
php ryra gen:mail OrderPaid --module=order
```

Command to create file `modules/order/src/Mails/OrderPaid.php`:

```php
<?php

namespace Ryra\Modules\Order\Mails;

use Ryra\Core\Mail\Mailable;
use Ryra\Core\Mail\Mailables\Attachment;
use Ryra\Core\Mail\Mailables\ContentInterface;
use Ryra\Core\Mail\Mailables\Envelope;
use Ryra\Core\Mail\Mailables\Headers;
use Ryra\Core\Mail\Mailables\View;

class OrderPaid extends Mailable
{
    public function __construct(
        public int $orderId,
        public int $total,
    ) {}

    // Email subject
    public function envelope(): Envelope
    {
        return new Envelope(subject: "Order #{$this->orderId} has been paid");
    }

    // Email content
    public function content(): ContentInterface
    {
        return new View('@order/mails/OrderPaid.twig', [
            'orderId' => $this->orderId,
            'total' => $this->total,
        ]);
    }

    // Attached files (optional)
    public function attachments(): ?array
    {
        return [
            Attachment::fromStorage("invoices/{$this->orderId}.pdf")->as('hoa-don.pdf'),
        ];
    }

    // Additional headers (optional)
    public function headers(): ?Headers
    {
        return new Headers(text: ['X-Order-Id' => (string) $this->orderId]);
    }
}
```

View located at `modules/order/views/mails/OrderPaid.twig`.

Send:

```php
Mail::to($customer->email)->send(new OrderPaid($order->id, $order->total));

// Include cc/bcc
Mail::to($customer->email)
    ->cc('ke-toan@example.com')
    ->send(new OrderPaid($order->id, $order->total));
```

### Content types

| Class | Description |
|-------|-------|
| `View($path, $variables)` | Render view Twig to HTML |
| `Markdown($markdown)` | Convert Markdown string to HTML |
| `Html($html)` | Available HTML |
| `Text($text)` | Plain text |

```php
use Ryra\Core\Mail\Mailables\Markdown;

public function content(): ContentInterface
{
    return new Markdown("# Thank you\nThe order **#{$this->orderId}** has been paid.");
}
```

### Attached files

```php
Attachment::fromPath('/var/data/report.pdf');                  // absolute path
Attachment::fromStorage('invoices/1.pdf');                     // calculated from the storage/ directory
Attachment::fromData(fn () => $csvContent, 'export.csv');      // Content generated at runtime

Attachment::fromPath($path)->as('ten-hien-thi.pdf')->withMime('application/pdf');
```

### Further customization using `using`

`using()` receives the object `Symfony\Component\Mime\Email`, used to do things that don't have their own functions:

```php
use Symfony\Component\Mime\Email;

public function envelope(): Envelope
{
    return (new Envelope(subject: 'Urgent'))
        ->using(fn (Email $email) => $email->priority(Email::PRIORITY_HIGH));
}
```

## 4. Send after returning response

Sending email via SMTP may take a few seconds. Use `defer()` so that mail is sent **after** the request is processed, the user does not have to wait:

```php
Mail::to($user->email)->defer(new WelcomeMail($user->name));

return Response::json(['message' => 'Registered successfully'], 201);
```

## 5. Choose a mailer other than the default mailer

```php
Mail::driver('sendgrid')->to('an@example.com')->subject('...')->html('...')->send();
```

## 6. Remember

- Each call to `Mail::...` will create a new email, so the recipient and content are not mixed between sends.
- Set the recipient with `Mail::to()`, `cc()`, `bcc()` before calling `send()`. Mailable's `Envelope` is used to declare headers and customize `using`.
- When developing, you can use [Mailtrap](https://mailtrap.io) (`MAIL_MAILER=mailtrap`) to view mail without actually sending it.
