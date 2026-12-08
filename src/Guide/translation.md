# Multilingual (Translation)

## 1. Configuration

File [config/translation.php](../../config/translation.php):

```php
'locale' => env('APP_LOCALE', 'vi'),          // default language
'fallback' => env('APP_FALLBACK_LOCALE', 'en'), // Used when no translation is found
'available_locales' => ['vi', 'en'],          // languages allow
'paths' => [base_path('lang')],               // folder containing translation files
```

If you want to support more languages, add the language code to `available_locales`.

## 2. Translation file

Structure: `lang/{locale}/{group}.php`. Each file returns an array.

```
lang/
├── vi/
│   ├── messages.php
│   └── validation.php
└── en/
    ├── messages.php
    └── validation.php
```

```php
// lang/vi/messages.php
return [
    'welcome' => 'Hello, :name!',
    'cart' => [
        'empty' => 'Cart is empty',
    ],
    'items' => '{0} No products|{1} One product|[2,*] :count products',
];
```

## 3. Translate

```php
t('messages.welcome', ['name' => 'An']);   // "Hello, An!"
t('messages.cart.empty');                   // dot to go deeper into the array
t('messages.welcome', ['name' => 'An'], 'en'); // forced to use another language
t('messages.not_exist');                    // not found: return key "messages.not_exist"
```

The first part of the key (before the first dot) is the **filename**, the rest is the path in the array.

### Replace parameters

Supports both `:name` and `{name}`:

| In the translation file | Results with `['name' => 'an']` |
|-----------------|--------------------------------|
| `:name` | `an` |
| `:Name` | `An` (first letter capitalized) |
| `:NAME` | `AN` (all caps) |
| `{name}` | `an` |

### Plural

When transmitting `count` and the translation has the character `|`, the framework automatically chooses the appropriate form:

```php
t('messages.items', ['count' => 0]);   // "There are no products"
t('messages.items', ['count' => 1]);   // "One product"
t('messages.items', ['count' => 5]);   // "5 products"
t('messages.items', ['count' => $cart->items]); // Passing array/Countable automatically counts
```

### In Twig

```twig
{{ t('messages.welcome', {name: user.name}) }}
{{ 'messages.cart.empty'|t }}
```

## 4. Change the language for the current request

```php
use Ryra\Core\App;

App::setLocale('en');     // throws error if 'en' is not in available_locales
App::getLocale();         // 'en'

translator()->getAvailableLocales();
translator()->isValidLocale('ja');   // false
```

The language is saved **separately for each request (coroutine)**, so changing the language in one request does not affect other requests. The usual way is to write a middleware that reads the `Accept-Language` header and then calls `App::setLocale()`:

```php
public function handle(Request $request, Closure $next): Response
{
    $locale = $request->getPreferredLanguage(translator()->getAvailableLocales());
    if ($locale) {
        App::setLocale($locale);
    }
    return $next($request);
}
```
