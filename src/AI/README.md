# Component AI

The abstraction layer allows working with multiple AI providers via the same API, including
Vector repository for semantic search (RAG).

Changing the supplier is just changing a line in `config/ai.php`, not the business code
must fix.

## Architecture

In accordance with the Manager + Driver model such as `core/Cache` and `core/Mail`:

| Service | Facade | Role |
|---|---|---|
| `ai` | `AI` | Conversation: Claude, OpenAI, Gemini |
| `ai.embedding` | `Embedding` | Embed text into vector |
| `ai.vector` | `VectorStore` | Save and search vectors |
| `ai.memory` | `ChatMemory` | Conversation history |

All drivers talk through the contract in `core/Contracts/AI/`, so module
Business depends only on interface.

## Chat

```php
use Ryra\Core\AI\Facade\AI;

$text = AI::chat()
    ->system('You are an assistant to a tour guide.')
    ->user('Summary of day 1 itinerary of Ha Long tour.')
    ->text();
```

Change provider for just one call:

```php
AI::chat('openai')->model('gpt-4o')->user('Hello')->text();
AI::chat('gemini')->user('Hello')->text();
```

Get full information instead of just text strings:

```php
$response = AI::chat()->user('Hello')->call();

$response->text;                     // reply content
$response->usage->totalTokens();     // number of tokens used
$response->finishReason;             // Stop | Length | ToolCalls | Refusal...
$response->finishReason->isTruncated();  // cut off because max_tokens ceiling was reached
```

### Streaming

```php
foreach (AI::chat()->user('Write tour reports')->stream() as $chunk) {
    echo $chunk->text;
}
```

Just push the token out and keep the final result to save the DB:

```php
$response = AI::chat()
    ->user('Write tour reports')
    ->streamTo(fn ($chunk) => $socket->push($chunk->text));

$report->update(['content' => $response->text]);
```

Streaming based on `Http::stream()` of `core/HttpClient` (using `write_func` of
Swoole) should not block the worker and push the token wherever it arrives.

## Tool calling

Declare the tool using attributes, the parameter schema is inferred from the PHP data type:

```php
use Ryra\Core\AI\Tool\Attributes\Tool;
use Ryra\Core\AI\Tool\Attributes\ToolParam;

class TourTools
{
    #[Tool('Get the recorded cost of a tour')]
    public function getTourExpenses(
        #[ToolParam('Tour ID')] string $tourId,
        #[ToolParam('Browsing status', enum: ['moi', 'da_duyet', 'da_thanh_toan'])]
        ?string $status = null,
    ): array {
        return Expense::query()->where('tour_id', $tourId)->get()->toArray();
    }
}
```

```php
$answer = AI::chat()
    ->user('How much has been spent on Tour T123 and is there anything left unapproved?')
    ->tools([new TourTools()])
    ->text();
```

When the model requests to call the tool, `ChatClient` executes itself and sends the results back to the server
when there is a final answer (default maximum 5 rounds, change to `maxToolIterations()`).
The tool that throws an exception will be returned to the model as an error so it can take care of itself
for interrupting the conversation.

The tool does not have a handler, so the lib returns `toolCalls` and leaves it to the client side
processing — suitable for operations that require user confirmation on the interface.

## Structured output

```php
$data = AI::chat()
    ->user('Extract cost information from this invoice.')
    ->schema([
        'type' => 'object',
        'properties' => [
            'so_tien' => ['type' => 'integer'],
            'loai'    => ['type' => 'string', 'enum' => ['an_uong', 've', 'khac']],
        ],
        'required' => ['so_tien', 'loai'],
    ])
    ->json();
```

## Attach photos

```php
use Ryra\Core\AI\Message\Media;

AI::chat()
    ->user('How much is this invoice?', [Media::fromPath($invoicePath)])
    ->text();
```

## Sample prompt

Instead of concatenating scattered strings in the code. Missing variables will immediately report an error instead
quietly sent `{ten_tour}` to the model.

```php
use Ryra\Core\AI\Template\PromptTemplate;
use Ryra\Core\AI\Message\Role;

AI::chat()
    ->template('You are {cong_ty}'s assistant.', ['cong_ty' => 'OneGuide'], Role::System)
    ->template('Summary of tour costs {ma_tour} according to {tieu_chi}.', [
        'ma_tour' => 'T123',
        'tieu_chi' => ['cost type', 'browsing status'],  // array -> bullet points
    ])
    ->text();

// The prompt is long so put it in a separate file for easy review via git
$template = PromptTemplate::fromFile(base_path('resources/prompts/bao-cao.txt'));
```

## Load documents into vector warehouse (ETL)

Long documents **must** be cut into small pieces before embedding: embed an entire file
into a vector would dilute the semantics, making the search almost useless.

```php
use Ryra\Core\AI\Document\Ingestor;
use Ryra\Core\AI\Document\Reader\DirectoryReader;
use Ryra\Core\AI\Facade\VectorStore;

$soDoan = (new Ingestor(VectorStore::driver()))
    ->read(new DirectoryReader(base_path('docs/tour')))
    ->split(chunkSize: 800, chunkOverlap: 100)
    ->into('lich_trinh')
    ->run();
```

Available Readers: `TextReader`, `MarkdownReader` (separated by title), `HtmlReader`,
`JsonReader`, `CsvReader`, `ExcelReader`, `PdfReader`, `DirectoryReader` (optional
reader follows the file). Add new format using `DirectoryReader::register()`.

If you want to preview the shredding results without having to spend money calling the embedded API, use it
`->collect()` thay cho `->run()`.

Cutting way:

| Splitter | Measured by | Use when |
|---|---|---|
| `CharacterTextSplitter` | character | default, recursive separation by paragraph → line → sentence → word |
| `TokenTextSplitter` | estimated tokens | need to control the amount of context stuffed into prompt |

`PdfReader` needs to add `smalot/pdfparser` or command `pdftotext`; lack of both will
Report an error clearly and do not return empty content.

## Vector repository and RAG

```php
use Ryra\Core\AI\Facade\VectorStore;
use Ryra\Core\AI\VectorStore\Document;

// Manual indexing (no Ingestor)
VectorStore::add([
    Document::make('Day 1: pick up guests at Noi Bai airport...', ['tour_id' => 'T123']),
    Document::make('Day 2: visit Ha Long Bay...', ['tour_id' => 'T123']),
], collection: 'lich_trinh');

// Search semantically
$docs = VectorStore::search('Where are guests picked up?', topK: 3, filter: ['tour_id' => 'T123']);
```

In fact, let `RetrievalAdvisor` do all the retrieval and context stuffing — see
Advisor section below.

If you need more detailed control, use `SearchQuery`:

```php
use Ryra\Core\AI\VectorStore\SearchQuery;

VectorStore::search(
    SearchQuery::make('Food expenses')
        ->topK(5)
        ->threshold(0.75)          // Discard results that are not relevant enough
        ->filter(['tour_id' => 'T123', 'loai' => ['an_uong', 've']])
        ->collection('chi_phi'),
);
```

### Select the driver for the vector repository

The two groups differ in how to find the nearest neighbor:

| Driver | How to find | Use when |
|---|---|---|
| `memory` | full, cosine browsing in PHP | test, data is reloaded each time it runs |
| `file` | full, cosine browsing in PHP | several thousand documents, don't want to add infrastructure |
| `database` | full, cosine browsing in PHP | up to several tens of thousands of records, taking advantage of the existing DB |
| `pgvector` | HNSW in PostgreSQL | big data but still want to be in main DB |
| `qdrant` | HNSW, dedicated vector DB | big data, need advanced vector features |
| `elasticsearch` | kNN on `dense_vector` | Elasticsearch is already available in the system |

The entire review group gives **absolutely accurate results** but the cost increases
calculated according to the number of documents. The HNSW group is searching *approximately*: many times faster, exchange
It is possible to miss some results at the edges.

The scoring algorithm is at `VectorStore/Similarity.php` (cosine, dot, euclidean)
and `AbstractVectorDriver::rank()`.

### Table needs to be created

`database` (MySQL/PostgreSQL):

```sql
CREATE TABLE ai_vector_documents (
    id          VARCHAR(64)  NOT NULL PRIMARY KEY,
    collection  VARCHAR(120) NOT NULL,
    content     LONGTEXT     NOT NULL,
    metadata    JSON         NULL,
    embedding   JSON         NOT NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ai_vector_collection (collection)
);
```

`pgvector` — see full instructions in `VectorStore/Drivers/PgVectorDriver.php`.
Note that the number of dimensions declared in `VECTOR(...)` must match `dimensions` of embedding
driver, deviation is a wrong or rejected result.

## Advisor

Advisor wraps around each model call, intervening both before sending and after
receive. Thanks to that, remembering conversations, stuffing context, and recording logs doesn't have to be repeated
in each call.

```php
use Ryra\Core\AI\Advisor\ChatMemoryAdvisor;
use Ryra\Core\AI\Advisor\LoggerAdvisor;
use Ryra\Core\AI\Advisor\RetrievalAdvisor;
use Ryra\Core\AI\Advisor\SafeGuardAdvisor;
use Ryra\Core\AI\Facade\ChatMemory;
use Ryra\Core\AI\Facade\VectorStore;

$answer = AI::chat()
    ->user($cauHoi)
    ->advisors(
        new SafeGuardAdvisor(['credit card number', 'password']),
        new RetrievalAdvisor(VectorStore::driver(), topK: 4, filter: ['tour_id' => $tourId]),
        new ChatMemoryAdvisor(ChatMemory::driver(), "tour:{$tourId}:user:{$userId}"),
        new LoggerAdvisor(logger()),
    )
    ->text();
```

| Advisor | Order | Jobs |
|---|---|---|
| `LoggerAdvisor` | 0 | Record model, time, token used |
| `SafeGuardAdvisor` | 10 | Block prohibited content, **don't call models** so it doesn't cost money |
| `RetrievalAdvisor` | 50 | Find related documents and insert them into prompt (RAG) |
| `ChatMemoryAdvisor` | 80 | Load history before sending, save new turns after receiving |

The small number `order` runs first and is on the outside. If you write your own advisor, you will inherit it
`BaseAdvisor`; Not calling `$next($request)` means completely blocking the request and returning it automatically
feedback.

Advisor works with `call()` and `streamTo()`. Particularly `stream()` returns generator
so the advisor cannot run — calling `stream()` once the advisor has been registered will give a clear error message
instead of quietly ignoring it.

## Conversational memory

```php
use Ryra\Core\AI\Facade\ChatMemory;

// Usually used indirectly via ChatMemoryAdvisor, but calling directly is also possible
ChatMemory::messages("tour:{$tourId}");
ChatMemory::clear("tour:{$tourId}");
```

`MessageWindowChatMemory` only keeps the last N turns (default 20). Message system
is always retained, and the window is cut so as not to leave orphaned `tool_result` —
If the corresponding assistant is missing, the provider will reject the request.

## Add new supplier

Fastest way: if the service speaks the same OpenAI protocol, just change `base_url`
in `config/ai.php`, no need to write code (applies to Azure OpenAI, Groq,
Together, OpenRouter, Ollama...).

```php
'local' => [
    'driver'   => \Ryra\Core\AI\Drivers\OpenAIDriver::class,
    'base_url' => 'http://localhost:11434/v1',
    'api_key'  => 'ollama',
    'model'    => 'llama3.1',
],
```

If the protocol is different, write the legacy driver `AbstractDriver` and register:

```php
AI::extend('mistral', fn (array $config) => new MistralDriver($config));
```

This method applies to both `Embedding::extend()` and `VectorStore::extend()`.

## Note according to each supplier

The driver has already handled the following differences, no need to worry when using:

- **Claude**: `max_tokens` is required; Opus 5 / Sonnet 5 **rejected**
  `temperature` and `top_p` (return 400) should be ignored by the driver — adjust behavior
  with prompt and `effort()`. System prompt is separate and cacheable
  (`->system($text, cacheable: true)`), is worth using because the system prompt often repeats
  between requests.
- **OpenAI**: use `max_completion_tokens`; If you want to have usage while streaming, you must turn it on
  `stream_options.include_usage` (driver turns on automatically).
- **Gemini**: private `contents`/`parts` structure, `assistant` called `model`, and
  accepts only a subset of the JSON Schema — the driver automatically filters out invalid keys.

## Test

```bash
./vendor/bin/phpunit core/AI/Tests
```

Test using fake model and transport so no calls outside the network, no API key needed.

### Test with real API

```bash
export GEMINI_API_KEY=...        # hoac ANTHROPIC_API_KEY / OPENAI_API_KEY
docker compose exec php php core/AI/Tests/Live/run.php
```

Any supplier that does not have a key can ignore it. This set checks things that are only revealed when
real call: was the payload rejected, did the real SSE parse correctly, dimension number
Does the vector match the config, does the tool calling run completely?

Must run in a container because `core/HttpClient` uses `Swoole\Coroutine\Http\Client`
— This client needs Swoole to have OpenSSL to call HTTPS.

## Special note for Gemini 3

Gemini 3 series enables default thinking and **shared thinking part
`maxOutputTokens`**. With `maxTokens(100)`, the model can spend 400 tokens for speculation
Think and come back with a dead end sentence. Control with:

```php
AI::chat('gemini')->thinking(false)->user('...')->text();   // thinkingLevel: minimal
AI::chat('gemini')->effort('low')->user('...')->text();     // thinkingLevel: low
```

The driver also keeps and sends back `thoughtSignature` when the tool calls — without it
Gemini 3 returns 400.
