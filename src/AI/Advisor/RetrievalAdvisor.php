<?php

namespace Ryra\Core\AI\Advisor;

use Closure;
use Ryra\Core\AI\Response\ChatResponse;
use Ryra\Core\AI\Template\PromptTemplate;
use Ryra\Core\AI\VectorStore\Document;
use Ryra\Core\AI\VectorStore\SearchQuery;
use Ryra\Core\Contracts\AI\VectorStore;

/**
 * RAG: takes the user's question and searches it in the vector repository and then inserts the search document
 * be prompted before sending it to the model.
 *
 * Thanks to that, the model responds based on system data instead of making things up from memory.
 * The list of used documents is saved in context so that the upper layer can cite the source.
 */
class RetrievalAdvisor extends BaseAdvisor
{
    public const CONTEXT_KEY = 'retrieved_documents';

    protected const DEFAULT_TEMPLATE = <<<'TXT'
        Answer based on the material below. If the document does not contain information
        If necessary, state clearly that it was not found instead of speculating.

        <tai_lieu>
        {context}
        </tai_lieu>
        TXT;

    protected PromptTemplate $template;

    /**
     * @param array<string, mixed> $filter Filter condition by metadata.
     */
    public function __construct(
        protected VectorStore $store,
        protected int $topK = 4,
        protected float $threshold = 0.0,
        protected array $filter = [],
        protected ?string $collection = null,
        ?PromptTemplate $template = null,
    ) {
        $this->template = $template ?? PromptTemplate::make(static::DEFAULT_TEMPLATE);
        $this->order = 50;
    }

    public function advise(ChatRequest $request, Closure $next): ChatResponse
    {
        $question = $request->lastUserMessage()?->content;

        if ($question === null || trim($question) === '') {
            return $next($request);
        }

        $documents = $this->store->search(
            SearchQuery::make($question)
                ->topK($this->topK)
                ->threshold($this->threshold)
                ->filter($this->filter)
                ->collection($this->collection),
        );

        $request->withContext(static::CONTEXT_KEY, $documents);

        // If you can't find anything, just let the model answer for itself, inserting an empty document block
        // just disturbs the prompt.
        if ($documents !== []) {
            $request->prependSystem($this->template->render(['context' => $this->format($documents)]));
        }

        return $next($request);
    }

    /**
     * @param array<int, Document> $documents
     */
    protected function format(array $documents): string
    {
        $blocks = [];

        foreach ($documents as $index => $document) {
            $source = $document->metadata('source', $document->metadata('file_name', $document->id));

            $blocks[] = sprintf("[%d] (source: %s)\n%s", $index + 1, $source, $document->content);
        }

        return implode(PHP_EOL . PHP_EOL, $blocks);
    }
}
