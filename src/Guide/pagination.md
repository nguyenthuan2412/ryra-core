# Pagination

There are two types of paging:

| Type | Function | When to use |
|------|-----|--------------|
| By page number | `paginate()` | The list needs to know the total number of pages, with buttons 1, 2, 3, ... |
| Follow pointer | `cursorPaginate()` | Huge list, infinite scroll, feed. Faster because it doesn't need `COUNT(*)` and doesn't use `OFFSET` |

## 1. Pagination by page number

```php
$books = Book::query()
    ->where('status', 'published')
    ->orderBy('created_at', 'desc')
    ->paginate(20);          // 20 records per page, page number from ?page=

return Response::json($books);
```

JSON result:

```json
{
  "current_page": 2,
  "data": [ ... ],
  "first_page_url": "http://localhost:9090/api/books?page=1",
  "from": 20,
  "last_page": 5,
  "last_page_url": "http://localhost:9090/api/books?page=5",
  "next_page_url": "http://localhost:9090/api/books?page=3",
  "path": "http://localhost:9090/api/books",
  "per_page": 20,
  "prev_page_url": "http://localhost:9090/api/books?page=1",
  "to": 40,
  "total": 95
}
```

### You should validate page numbers via DTO

`paginate()` reads `?page=` directly without checking**. Values like `?page=abc` or `?page=0` will cause error 500. So please validate first and then pass the page number explicitly:

```php
class ListBookDTO extends ValidatedDTO
{
    #[IsOptional] #[IsInteger(transform: true)] #[Min(1)]
    public $page;

    #[IsOptional] #[IsInteger(transform: true)] #[Min(1)] #[Max(100)]
    public $per_page;
}

#[Get(uri: '/')]
public function index(ListBookDTO $dto): JsonResponse
{
    $books = Book::query()->paginate($dto->per_page ?? 20, $dto->page ?? 1);
    return Response::json($books);
}
```

### Work with object `Paginator`

```php
$books->getData();         // Collection of records for the current page
$books->getTotal();        // total number of records
$books->getTotalPage();    // total number of pages
$books->getCurrentPage();
$books->getPerPage();
$books->getFrom();         // starting position (offset)
$books->getTo();
$books->toArray();         // array like JSON above

foreach ($books as $book) { /*Browse directly*/ }

// Call Collection's function to transform data, paging information remains the same
$books->map(fn ($b) => ['id' => $b->id, 'title' => $b->title]);
```

## 2. Pagination by pointer

```php
$posts = Post::query()
    ->orderBy('id', 'desc')
    ->cursorPaginate(20);    // cursor read from ?cursor=

return Response::json($posts);
```

```json
{
  "data": [ ... ],
  "path": "http://localhost:9090/api/posts",
  "per_page": 20,
  "next_cursor": "eyJpZCI6MTAwLCJfcG9pbnRzVG9OZXh0SXRlbXMiOnRydWV9",
  "next_page_url": "http://localhost:9090/api/posts?cursor=eyJpZCI6...",
  "prev_cursor": null,
  "prev_page_url": null
}
```

The client just needs to continue calling `next_page_url` until it equals `null`.

- Query **must have `orderBy`** according to a column with a unique value and index (usually `id`).
- Can't jump to "page 5". Can only go to the next or previous page.

## 3. Use with Query Builder

`paginate()` and `cursorPaginate()` can also be used on the query builder without a model attached:

```php
use Ryra\Core\Database\Facades\DB;

DB::table('orders')->where('user_id', $id)->paginate(10, $page);
```
