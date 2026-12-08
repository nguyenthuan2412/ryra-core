<?php

namespace Ryra\Core\AI\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\AI\Document\Ingestor;
use Ryra\Core\AI\Document\Reader\CsvReader;
use Ryra\Core\AI\Document\Reader\DirectoryReader;
use Ryra\Core\AI\Document\Reader\HtmlReader;
use Ryra\Core\AI\Document\Reader\JsonReader;
use Ryra\Core\AI\Document\Reader\MarkdownReader;
use Ryra\Core\AI\Document\Reader\TextReader;
use Ryra\Core\AI\Document\Splitter\CharacterTextSplitter;
use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\AI\Tests\Fixtures\FakeEmbeddingModel;
use Ryra\Core\AI\VectorStore\Drivers\MemoryDriver;
use Ryra\Core\AI\VectorStore\SearchQuery;

class DocumentReaderTest extends TestCase
{
    protected string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir() . '/ryra_docs_' . uniqid();
        mkdir($this->folder, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->folder);

        parent::tearDown();
    }

    protected function write(string $name, string $content): string
    {
        $path = $this->folder . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    public function test_doc_file_van_ban(): void
    {
        $path = $this->write('note.txt', 'Notes on Ha Long tour.');

        $documents = (new TextReader($path, ['tour_id' => 'T123']))->read();

        $this->assertCount(1, $documents);
        $this->assertSame('Notes on Ha Long tour.', $documents[0]->content);
        $this->assertSame('T123', $documents[0]->metadata('tour_id'));
        $this->assertSame('note.txt', $documents[0]->metadata('file_name'));
    }

    public function test_bao_loi_ro_khi_thieu_file(): void
    {
        $this->expectException(AIException::class);
        $this->expectExceptionMessage('Document file not found');

        (new TextReader($this->folder . '/khong-co.txt'))->read();
    }

    public function test_markdown_tach_theo_tieu_de(): void
    {
        $path = $this->write('lich-trinh.md', <<<'MD'
        # Ha Long Tour

        ## Day 1
        Pick up guests at Noi Bai airport.

        ## Day 2
        Visit Ha Long Bay.
        MD);

        $documents = (new MarkdownReader($path))->read();

        $this->assertCount(3, $documents);
        $this->assertSame('Day 1', $documents[1]->metadata('heading'));
        $this->assertStringContainsString('Noi Bai', $documents[1]->content);
        // Keep the headline in the content so the model knows what item it's talking about.
        $this->assertStringContainsString('## Day 2', $documents[2]->content);
    }

    public function test_markdown_khong_tach_khi_tat(): void
    {
        $path = $this->write('a.md', "#A\n\n## B\ncontent");

        $this->assertCount(1, (new MarkdownReader($path, splitLevel: 0))->read());
    }

    public function test_html_bo_script_va_style(): void
    {
        $path = $this->write('page.html', <<<'HTML'
        <html><head><title>Ha Long</title><style>body{color:red}</style></head>
        <body><script>alert(1)</script><p>Ha Long Bay is a heritage.</p></body></html>
        HTML);

        $documents = (new HtmlReader($path))->read();

        $this->assertStringContainsString('Ha Long Bay is a heritage.', $documents[0]->content);
        $this->assertStringNotContainsString('alert', $documents[0]->content);
        $this->assertStringNotContainsString('color:red', $documents[0]->content);
        $this->assertSame('Ha Long', $documents[0]->metadata('title'));
    }

    public function test_csv_moi_dong_mot_tai_lieu(): void
    {
        $path = $this->write('chi-phi.csv', "muc,so_tien,tour_id\nLunch,500000,T123\nTourism ticket,250000,T124\n");

        $documents = (new CsvReader($path, metadataColumns: ['tour_id']))->read();

        $this->assertCount(2, $documents);
        // Present "column: value" so the model understands the context.
        $this->assertStringContainsString('Category: Lunch', $documents[0]->content);
        $this->assertStringContainsString('so_tien: 500000', $documents[0]->content);
        $this->assertSame('T123', $documents[0]->metadata('tour_id'));
        $this->assertSame(1, $documents[0]->metadata('row'));
    }

    public function test_csv_chiu_duoc_dong_thieu_cot(): void
    {
        $path = $this->write('lech.csv', "a,b,c\n1,2\n1,2,3,4\n");

        $documents = (new CsvReader($path))->read();

        $this->assertCount(2, $documents);
        $this->assertStringContainsString('a: 1', $documents[0]->content);
    }

    public function test_json_doc_mang_va_theo_pointer(): void
    {
        $path = $this->write('tours.json', json_encode([
            'data' => [
                'items' => [
                    ['ten' => 'Ha Long', 'gia' => 3000000],
                    ['ten' => 'Sa Pa', 'gia' => 2500000],
                ],
            ],
        ]));

        $documents = (new JsonReader($path, pointer: 'data.items', metadataKeys: ['ten']))->read();

        $this->assertCount(2, $documents);
        $this->assertStringContainsString('Name: Ha Long', $documents[0]->content);
        $this->assertSame('Sa Pa', $documents[1]->metadata('ten'));
    }

    public function test_json_bao_loi_khi_pointer_sai(): void
    {
        $path = $this->write('a.json', '{"a":1}');

        $this->expectException(AIException::class);
        $this->expectExceptionMessage('JSON pointer "b.c" not found');

        (new JsonReader($path, pointer: 'b.c'))->read();
    }

    public function test_json_bao_loi_khi_file_hong(): void
    {
        $path = $this->write('hong.json', '{khong phai json}');

        $this->expectException(AIException::class);
        $this->expectExceptionMessage('Invalid JSON');

        (new JsonReader($path))->read();
    }

    public function test_directory_reader_chon_dung_reader_theo_duoi_file(): void
    {
        $this->write('a.txt', 'plain text');
        $this->write('b.md', "## Item\nmarkdown content");
        $this->write('c.csv', "cot\ngia tri");
        $this->write('d.xyz', 'format not supported');

        $documents = (new DirectoryReader($this->folder))->read();

        $sources = array_map(static fn ($doc): string => $doc->metadata('file_name'), $documents);

        $this->assertContains('a.txt', $sources);
        $this->assertContains('b.md', $sources);
        $this->assertContains('c.csv', $sources);
        // Strange files are ignored without ruining the entire scan.
        $this->assertNotContains('d.xyz', $sources);
    }

    public function test_directory_reader_loc_theo_duoi_file(): void
    {
        $this->write('a.txt', 'one');
        $this->write('b.md', 'hai');

        $documents = (new DirectoryReader($this->folder, extensions: ['txt']))->read();

        $this->assertCount(1, $documents);
    }

    public function test_ingestor_chay_ca_day_chuyen(): void
    {
        $this->write('lich-trinh.txt', str_repeat('One day welcoming guests at Noi Bai airport. ', 20));

        $store = new MemoryDriver(new FakeEmbeddingModel());

        $written = (new Ingestor($store))
            ->read(new DirectoryReader($this->folder))
            ->split(chunkSize: 100, chunkOverlap: 20)
            ->into('lich_trinh')
            ->run();

        $this->assertGreaterThan(1, $written);
        $this->assertSame($written, $store->count('lich_trinh'));

        $results = $store->search(SearchQuery::make('welcome guests')->collection('lich_trinh'));
        $this->assertNotEmpty($results);
    }

    public function test_ingestor_xem_truoc_khong_ghi_vao_kho(): void
    {
        $store = new MemoryDriver(new FakeEmbeddingModel());

        $chunks = (new Ingestor($store))
            ->add(new \Ryra\Core\AI\VectorStore\Document('a', str_repeat('long content. ', 30)))
            ->transform(new CharacterTextSplitter(chunkSize: 60, chunkOverlap: 0))
            ->collect();

        $this->assertGreaterThan(1, count($chunks));
        // collect() is for preview only, does not require calling the embedded API.
        $this->assertSame(0, $store->count());
    }

    public function test_ingestor_chia_lo_khi_ghi(): void
    {
        $store = new MemoryDriver($embeddings = new FakeEmbeddingModel());

        $documents = [];
        for ($i = 0; $i < 25; $i++) {
            $documents[] = new \Ryra\Core\AI\VectorStore\Document("doc-{$i}", "content {$i}");
        }

        (new Ingestor($store))->add($documents)->batchSize(10)->run();

        // 25 documents, 10 each -> 3 embedded API calls.
        $this->assertSame(3, $embeddings->calls);
        $this->assertSame(25, $store->count());
    }
}
