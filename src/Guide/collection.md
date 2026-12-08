# Collection, Arr, Str & Date

Utility classes for handling arrays, strings, and dates and times. The API is similar to Laravel, so if you are familiar with Laravel you can use it immediately.

---

## 1. Collection

The query result `get()` is always `Collection`. You can also create your own using `collect()`:

```php
$books = collect([
    ['id' => 1, 'title' => 'Cricket', 'price' => 50000, 'genre' => 'thieu-nhi'],
    ['id' => 2, 'title' => 'Turn off the Lights', 'price' => 70000, 'genre' => 'van-hoc'],
    ['id' => 3, 'title' => 'Red Number',   'price' => 65000, 'genre' => 'van-hoc'],
]);

$books->count();                              // 3
$books->pluck('title');                       // ['Cricket', 'Turn off the Lights', 'Red Number']
$books->pluck('title', 'id');                 // [1 => 'Cricket', 2 => 'Turn off the Lights', ...]
$books->sum('price');                         // 185000
$books->where('genre', 'van-hoc');            // filter by value
$books->whereIn('id', [1, 3]);
$books->filter(fn ($b) => $b['price'] > 60000);
$books->map(fn ($b) => $b['title']);
$books->first();                              // head element
$books->first(fn ($b) => $b['price'] > 60000);
$books->sortBy('price');
$books->sortByDesc('price');
$books->groupBy('genre');                     // ['thieu-nhi' => [...], 'van-hoc' => [...]]
$books->keyBy('id');                          // [1 => [...], 2 => [...], ...]
$books->chunk(2);                             // divided into groups of 2 elements
$books->unique('genre');
$books->contains('title', 'Red Number');
$books->isEmpty();
$books->values();                             // retype the index 0, 1, 2, ...
$books->toArray();
```

Functions like `map`, `filter`, `sortBy`, ... return **new collection**, the original collection remains intact. So we can call serially:

```php
$titles = $books
    ->where('genre', 'van-hoc')
    ->sortByDesc('price')
    ->pluck('title')
    ->values()
    ->all();
```

See full functions in [Collection.php](../Collection/Collection.php) and [EnumeratesValues.php](../Collection/Traits/EnumeratesValues.php).

## 2. Arr: normal array processing

```php
use Ryra\Core\Collection\Arr;

$data = ['user' => ['name' => 'An', 'address' => ['city' => 'Hanoi']]];

Arr::get($data, 'user.address.city');         // 'Hanoi' (use periods)
Arr::get($data, 'user.phone', 'no');    // default value
Arr::has($data, 'user.name');                 // true
Arr::set($data, 'user.phone', '0912');        // assign by dot
Arr::forget($data, 'user.address');
Arr::only($data['user'], ['name']);
Arr::except($data['user'], ['phone']);
Arr::pluck($rows, 'id');
Arr::first($rows, fn ($r) => $r['active']);
Arr::wrap('a');                               // ['a'], if it is already an array, keep it as it is
```

## 3. Str: string processing

```php
use Ryra\Core\Support\Str;

Str::slug('Cricket Adventure');    // 'de-men-phieu-luu-ky'
Str::camel('user_name');             // 'userName'
Str::snake('UserName');              // 'user_name'
Str::studly('user_name');            // 'UserName'
Str::kebab('UserName');              // 'user-name'
Str::title('Hello');              // 'Hello'
Str::lower('ABC'); Str::upper('abc');
Str::limit('A very long paragraph', 10);           // 'A passage of...'
Str::contains('hello world', 'world');            // true
Str::startsWith('0912345678', '09');
Str::endsWith('photo.jpg', ['.jpg', '.png']);
Str::after('user@example.com', '@');              // 'example.com'
Str::before('user@example.com', '@');             // 'user'
Str::replace('old', 'new', $text);
Str::mask('0912345678', '*', 3, 4);               // '091****678'
Str::random(32);                                  // secure random string
Str::uuid();
Str::ulid();
```

Write serially using `str()`:

```php
str('  Cricket Adventure  ')->trim()->slug()->limit(10);
```

## 4. Date: date and time

`Ryra\Core\Date\Date` inherits [Carbon](https://carbon.nesbot.com/docs/), so it can use all functions of Carbon.

```php
use Ryra\Core\Date\Date;

now();                                   // current time
now()->addDays(7);
now()->subMonth()->startOfMonth();
Date::parse('2026-11-09 08:00');
Date::createFromFormat('d/m/Y', '09/11/2026');

$date->format('d/m/Y H:i');
$date->diffForHumans();                  // '3 hours ago' (in current language)
$date->isPast();
$date->isWeekend();
$date->diffInDays($other);
```

Default time zone taken from `APP_TIMEZONE`.
