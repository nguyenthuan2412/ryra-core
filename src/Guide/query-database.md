# Database Query

## Important note: parameter order of `where`

> In Ryra, the **comparison operator is in the last parameter**:
>
> ```php
> where($column, $value, $operator = '=')
> ```
>
> Written in Laravel style `where('price', '>', 100)` **does not report error**, but generates incorrect SQL. The correct spelling is `where('price', 100, '>')`.
>
> `join()` is similar: `join($table, $first, $second, $operator = '=')`.

## Query Builder (qua Model)
```php
use Ryra\Modules\Tour\Models\Tour;

// Basic query
Tour::query()->find($id);                            // ?Tour
Tour::query()->get();                                // Collection of all records
Tour::query()->where('slug', $slug)->first();        // first record or null

// Calling statically directly on the model is also possible (create your own query)
Tour::where('status', 'active')->get();

// Where condition
Tour::query()->alias('t')
    ->where('t.status', 'active')                    // t.status = 'active'
    ->where('t.created_at', '2024-01-01', '>=')      // t.created_at >= '2024-01-01'
    ->where('t.price', 0, '>')                       // t.price > 0
    ->whereIn('t.type', ['a', 'b', 'c'])
    ->whereNull('t.deleted_at')
    ->get();

// Condition group: (a OR b)
Tour::query()
    ->where(function ($q) {
        $q->where('status', 'active')->orWhere('featured', 1);
    })
    ->get();

// Join: join($table, $column1, $column2, $operator = '=')
Tour::query()->alias('t')
    ->join('bookings b', 't.id', 'b.tour_id')
    ->leftJoin('customers c', 'b.customer_id', 'c.id')
    ->select('t.*', 'b.status', 'c.name')
    ->get();

// Aggregate function
Tour::query()->count();
Tour::query()->sum('price');
Tour::query()->avg('rating');
Tour::query()->max('created_at');

// Take a column
Tour::query()->pluck('name', 'id');                  // Collection [id => name]
Tour::query()->where('id', $id)->value('name');

// Arrange & limit
Tour::query()->orderBy('created_at', 'desc');
Tour::query()->limit(10, 20);                        // LIMIT 10 OFFSET 20
Tour::query()->limit(10)->offset(20);

// Pagination (see pagination.md)
Tour::query()->paginate($perPage, $page);
Tour::query()->cursorPaginate($perPage);
```

## Query Builder does not attach the model
```php
use Ryra\Core\Database\DB;

DB::table('orders')->where('user_id', $id)->orderBy('id', 'desc')->get();
DB::table('orders')->insertGetId(['user_id' => $id, 'total' => 100000]);
DB::table('orders')->where('id', $orderId)->update(['status' => 'paid']);
DB::table('orders')->where('id', $orderId)->delete();
DB::table('orders')->where('status', 'paid')->sum('total');

// SQL expression inside query builder
DB::table('orders')->selectRaw('DATE(created_at) AS day, SUM(total) AS revenue')->groupBy('day')->get();
DB::table('orders')->where('total', DB::raw('discount * 2'), '>')->get();   // total > discount * 2
```

> `DB::select(...)` is the query builder's **select column** function, equivalent to `SELECT col1, col2`. It is not a function that runs SQL statements.

## Raw Query
```php
use Ryra\Core\Database\DB;

$conn = DB::connection();            // default connection
$conn = DB::connection('mysql');     // connection by name in config/database.php

// Select: returns array of lines
$users = $conn->select('SELECT * FROM users WHERE status = ?', ['active']);
$user  = $conn->selectOne('SELECT * FROM users WHERE id = ?', [$id]);

// Insert / Update / Delete: returns the number of lines affected
$conn->insert('INSERT INTO logs (message) VALUES (?)', ['hello']);
$conn->update('UPDATE users SET status = ? WHERE id = ?', ['inactive', $id]);
$conn->delete('DELETE FROM sessions WHERE last_activity < ?', [$time]);

// Other statements (DDL, ...)
$conn->statement('TRUNCATE TABLE cache');
```

## Transaction
```php
DB::transaction(function () use ($orderId) {
    DB::table('orders')->where('id', $orderId)->update(['status' => 'paid']);
    DB::table('payments')->insert(['order_id' => $orderId, 'amount' => 100000]);
    // Automatically commit when successful, automatically rollback when there is an exception
});

// Self-control transactions
DB::beginTransaction();
try {
    // ...
    DB::commit();
} catch (\Throwable $e) {
    DB::rollBack();
    throw $e;
}
```

## Remember
- Start querying the model with `Model::query()`
- The operator of `where()` is located in the **third parameter**: `where('price', 100, '>')`
- Use `DB::table()` for modelless query builder, `DB::connection()->select()` for pure SQL
- Always pass parameters via placeholder `?` when writing pure SQL to avoid SQL injection
- Pagination returns the object `Paginator`, which has functions `->getData()`, `->getTotal()`, `->getTotalPage()`, ... (see [pagination.md](pagination.md))
