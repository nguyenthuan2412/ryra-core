# Ryra Core MongoDB

MongoDB ODM cho Ryra Core, dùng chung phong cách với `Ryra\Core\Database` (Model + Query Builder + Collection), nhưng thêm schema và validation kiểu Mongoose trước mỗi lần insert/update. Kết nối sử dụng extension [`async-mongo`](https://github.com/nguyenthuan2412/async-mongo) (`AsyncMongo\*`).

## Cấu hình

Config nằm trong `config/database.php` (đã có sẵn connection `mongodb`):

```php
'mongodb' => [
    'driver' => 'mongodb',
    'uri' => env('MONGODB_URI', 'mongodb://127.0.0.1:27017'),
    'database' => env('MONGODB_DATABASE', 'app'),
    'uri_options' => [],     // Client(uri, uriOptions, driverOptions)
    'driver_options' => [],  // mặc định typeMap => array
],
```

Đăng ký service provider:

```php
use Ryra\Core\MongoDB\MongoDBServiceProvider;

$provider = new MongoDBServiceProvider($app);
$provider->boot(); // đọc các connection có driver = 'mongodb' trong config/database.php
```

Hoặc cấu hình trực tiếp:

```php
use Ryra\Core\MongoDB\DB;

DB::configure([
    'mongodb' => [
        'driver' => 'mongodb',
        'uri' => 'mongodb://127.0.0.1:27017',
        'database' => 'app',
    ],
], 'mongodb');
```

## Model + schema + validation

Không cần định nghĩa collection/schema bên ngoài; model tự khai báo schema bằng attribute (hoặc static method `schema()` khi cần closure):

```php
use Ryra\Core\Database\Attributes\Hidden;
use Ryra\Core\Database\Attributes\Timestamps;
use Ryra\Core\MongoDB\Attributes\Collection;
use Ryra\Core\MongoDB\Attributes\Indexes;
use Ryra\Core\MongoDB\Attributes\Schema;
use Ryra\Core\MongoDB\Model\Model;

#[Collection('users')]
#[Schema([
    'name' => ['type' => 'string', 'required' => true, 'minLength' => 2],
    'email' => ['type' => 'string', 'required' => true, 'match' => '/^[^@\s]+@[^@\s]+\.[^@\s]+$/'],
    'age' => ['type' => 'int', 'min' => 0, 'max' => 150],
    'active' => ['type' => 'bool', 'default' => true],
    'role' => ['type' => 'string', 'enum' => ['admin', 'user'], 'default' => 'user'],
    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []],
    'address' => ['type' => 'object', 'schema' => [
        'city' => ['type' => 'string', 'required' => true],
        'zip' => ['type' => 'string', 'match' => '/^\d{5}$/'],
    ]],
])]
#[Timestamps]
#[Hidden(['password'])]
#[Indexes([
    ['key' => ['email' => 1], 'unique' => true],
])]
final class User extends Model
{
}
```

### Kiểu dữ liệu và rule hỗ trợ

- Types: `string`, `int`/`integer`, `float`/`number`, `bool`/`boolean`, `date`, `objectId`, `array`, `object`/`document`/`map`, `mixed`/`any`; có thể dùng union như `['string', 'null']`.
- Rules: `required`, `default` (giá trị hoặc closure trong `schema()`), `min`, `max`, `minLength`, `maxLength`, `enum`, `match`/`regex`, `validate`/`validator` (closure hoặc callable array), `items` (array items schema), `minItems`, `maxItems`, `uniqueItems`, nested `schema`/`properties`.
- Custom message dạng tuple: `'min' => [0, 'Score cannot be negative.']` hoặc `'validate' => ['validator' => fn ($v) => ..., 'message' => '...']`.
- `strict: true` (mặc định) bỏ field không khai báo trong schema như Mongoose; `#[Schema([...], strict: false)]` cho phép field tự do.
- Hỗ trợ `#[Fillable]`, `#[Guarded]`, `#[Hidden]`, `#[Appends]`, `#[Accessor]`, `#[Mutator]`, `#[Timestamps]` của `Ryra\Core\Database\Attributes`.
- `_id` mặc định type `objectId` và được tự thêm nếu schema không khai báo.

### Ví dụ sử dụng

```php
// insert: validate trước khi gửi lên MongoDB
$user = User::create([
    'name' => 'Alice',
    'email' => 'alice@example.com',
    'age' => '30', // tự cast sang int
]);

// validation thủ công
$draft = new User(['name' => 'A']);
if (!$draft->validate()) {
    $errors = $draft->validationErrors(); // ['name' => [...], 'email' => [...]]
}

try {
    User::create(['name' => 'A']);
} catch (\Ryra\Core\MongoDB\Validation\ValidationException $e) {
    $e->errors();
}

// update qua query builder: validate/cast update payload trước khi update
User::query()
    ->where('email', 'alice@example.com')
    ->update(['$set' => ['age' => 31]]);

// update từng model: chỉ validate field dirty
$user->age = 32;
$user->save();

$found = User::find($user->getKey());
$users = User::query()
    ->where('age', '>=', 18)
    ->whereIn('role', ['admin', 'user'])
    ->orderBy('name')
    ->limit(20)
    ->get();

$total = User::query()->where('active', true)->count();
$page = User::query()->orderBy('name')->paginate(15, 1);
$names = User::query()->orderBy('name')->pluck('name');

// index
User::createIndexes();
```

## Query Builder

Các method chính: `where`, `orWhere`, `whereIn`, `whereNotIn`, `whereNull`, `whereNotNull`, `whereBetween`, `whereNotBetween`, `whereLike`, `whereRegex`, `whereExists`, `whereAll`, `whereSize`, `whereElemMatch`, `whereRaw`, `orWhere...`, `select`, `addSelect`, `exclude`, `orderBy`, `orderByDesc`, `latest`, `oldest`, `limit`, `skip`, `forPage`, `get`, `first`, `firstOrFail`, `find`, `findOrFail`, `value`, `pluck`, `count`, `exists`, `doesntExist`, `paginate`, `cursor`, `chunk`, `each`, `insert`, `update`, `updateOne`, `replace`, `increment`, `decrement`, `delete`, `deleteOne`, `aggregate`, `distinct`, `when`, `unless`, `hint`, `collation`, `option`.

Query filter values cũng được cast theo schema (ví dụ `where('age', '30')` so sánh với int `30`, `_id` dạng hex string tự chuyển thành `ObjectId`). Update hỗ trợ validate các toán tử `$set`, `$setOnInsert`, `$unset`, `$inc`, `$mul`, `$min`, `$max`, `$push`, `$addToSet`, `$pull`, `$pullAll`, `$pop`, `$rename`, `$currentDate` và pipeline `$set`/`$addFields`/`$unset`.

## Raw DB / Connection

```php
DB::collection('logs')->insert(['level' => 'info', 'message' => 'hello']);
DB::collection('logs')->where('level', 'info')->delete();

$connection = DB::connection();
$connection->insertOne('logs', ['level' => 'info']);
$connection->findOne('logs', ['level' => 'info']);
$connection->countDocuments('logs');
$connection->ping();
$connection->disconnect();
```

## Tests

Tests nằm trong `src/MongoDB/Tests/`. Chúng được skip khi extension `AsyncMongo` chưa được cài; phần integration cần MongoDB chạy tại `MONGODB_URI` (mặc định `mongodb://127.0.0.1:27017`) và tự tạo/xoá database test riêng.
