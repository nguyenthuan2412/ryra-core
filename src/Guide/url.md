# URL generation

## 1. URL from path

```php
url('/books');                          // http://localhost:9090/books
url('/books', ['page' => 2]);           // http://localhost:9090/books?page=2
secure_url('/checkout');                // https://localhost:9090/checkout
```

Original URL taken from `APP_URL`, including its path: with `APP_URL=https://shop.vn/app`, `url('/books')` is `https://shop.vn/app/books`. A full `http(s)` URL is kept as it is. The function returns the object `Url`. When used as a string (string concatenation, input into JSON, ...), it is automatically converted to a string. If you want to get an explicit string, call `->toString()` or `(string)`.

## 2. URL from route name

Route name = `name` of `#[Group]` + `name` of route:

```php
#[Group(prefix: 'api/books', name: 'books.')]
class BookController
{
    #[Get(uri: '{slug}', name: 'show')]       // Full name: books.show
    public function show(string $slug) { /* ... */ }
}
```

```php
route('books.show', ['slug' => 'de-men']);                  // http://localhost:9090/api/books/de-men
route('books.show', ['slug' => 'de-men', 'ref' => 'home']); // ...?ref=home (extra parameter to query)
route('books.show', ['slug' => 'de-men'], absolute: false); // /api/books/de-men
route('not.exist');                                          // null
```

> **Note:** For routes that need to generate URLs with `route()`, declare parameters in the form `{id}`, without regex like `{id:\d+}`. The data type is checked using type hint `int $id` in the method.

Trong Twig:

```twig
<a href="{{ route('books.show', {slug: book.slug}) }}">{{ book.title }}</a>
```

## 3. Object `Url`

```php
use Ryra\Core\Url\Url;

$url = Url::parse('https://shop.vn/books?page=1#top');

$url->scheme();        // 'https'
$url->host();          // 'shop.vn'
$url->path();          // '/books'
$url->getQueryParam('page');   // '1'
$url->fragment();      // 'top'
$url->segments();      // ['books']

// with* functions return NEW OBJECT, the original object remains unchanged
$next = $url->withQueryParam('page', 2)->withoutQueryParam('sort')->withFragment(null);

// Components are encoded in the output, `%XX` sequences are kept
$url->withPath('/a b');        // https://shop.vn/a%20b?page=1#top

Url::current();        // URL of the current request
Url::base();           // App root URL (APP_URL)
Url::to('/books', ['q' => 'php']);
Url::isValidUrl('abc');        // false
```

## 4. signed URL

Used for links that do not require logging in but are not allowed to be edited, for example email confirmation links or file download links. Signature created with `APP_KEY`.

```php
// Permanent link
$link = signed_url('email.verify', ['user' => $user->id]);

// Link expires after 30 minutes
$link = signed_url('email.verify', ['user' => $user->id], now()->addMinutes(30));
$link = signed_url('email.verify', ['user' => $user->id], 1800);   // measured in seconds

// With any URL
$link = url('/download/report.pdf')->temporarySignedUrl(600);
```

Check in controller:

```php
use Ryra\Core\Url\Url;
use Ryra\Core\Http\Exception\AccessDeniedHttpException;

#[Get(uri: 'verify/{user}', name: 'verify')]
public function verify(int $user): JsonResponse
{
    if (!Url::current()->hasValidSignature()) {
        throw new AccessDeniedHttpException('The link is invalid or has expired');
    }
    // ...
}
```

> The signature is checked on **the entire URL** except the fragment (`#...`, never sent to the server), including `http`/`https` and the domain. If the app runs behind a reverse proxy (nginx, load balancer), declare the proxy IP in `trusted_proxies` in [config/app.php](../../config/app.php). Otherwise, the URL the server sees will be different from the signed URL, and the signature will be reported incorrectly.

> It is mandatory to set `APP_KEY` in `.env` (without it, signing and checking throw a `LogicException`), and this value cannot be changed after sending the link to the user. If you change the key, all old links will become invalid.
