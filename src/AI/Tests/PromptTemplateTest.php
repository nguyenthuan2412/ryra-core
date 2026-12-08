<?php

namespace Ryra\Core\AI\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\AI\Message\Role;
use Ryra\Core\AI\Template\PromptTemplate;
use Ryra\Core\AI\Tests\Fixtures\FakeChatModel;
use Ryra\Core\AI\ChatClient;
use Ryra\Core\AI\Response\ChatResponse;

class PromptTemplateTest extends TestCase
{
    public function test_thay_bien_trong_mau(): void
    {
        $template = PromptTemplate::make('Summarize tour {ten} in {so_cau} sentences.');

        $this->assertSame(
            'Summary of Ha Long tour in 3 sentences.',
            $template->render(['ten' => 'Ha Long', 'so_cau' => 3]),
        );
    }

    public function test_bao_loi_khi_thieu_bien(): void
    {
        // If the variable is missing and still sent, the model will receive the meaningless string "{so_cau}",
        // very difficult to detect. Block from the start.
        $this->expectException(AIException::class);
        $this->expectExceptionMessage('Missing prompt variables: so_cau');

        PromptTemplate::make('Summarize {ten} in {so_cau} sentence.')->render(['ten' => 'Ha Long']);
    }

    public function test_gia_tri_mac_dinh(): void
    {
        $template = PromptTemplate::make('Reply with {ngon_ngu}.', ['ngon_ngu' => 'Vietnamese']);

        $this->assertSame('Reply in Vietnamese.', $template->render());
        $this->assertSame('Reply in English.', $template->render(['ngon_ngu' => 'English']));
    }

    public function test_liet_ke_bien_co_trong_mau(): void
    {
        $template = PromptTemplate::make('{a} and {b} and {a}');

        $this->assertSame(['a', 'b'], $template->variables());
    }

    public function test_mang_tuan_tu_thanh_gach_dau_dong(): void
    {
        $rendered = PromptTemplate::make('Items:\\n{muc}')->render([
            'muc' => ['eat and drink', 'sightseeing tickets'],
        ]);

        $this->assertStringContainsString('- eating and drinking', $rendered);
        $this->assertStringContainsString('- sightseeing tickets', $rendered);
    }

    public function test_mang_khoa_thanh_json(): void
    {
        $rendered = PromptTemplate::make('{du_lieu}')->render([
            'du_lieu' => ['so_tien' => 500000],
        ]);

        $this->assertStringContainsString('"so_tien": 500000', $rendered);
    }

    public function test_with_khong_lam_thay_doi_mau_goc(): void
    {
        $base = PromptTemplate::make('{a}', ['a' => 'root']);
        $derived = $base->with(['a' => 'new']);

        $this->assertSame('root', $base->render());
        $this->assertSame('new', $derived->render());
    }

    public function test_nap_mau_tu_file(): void
    {
        $path = sys_get_temp_dir() . '/ryra_prompt_' . uniqid() . '.txt';
        file_put_contents($path, 'Hello {ten}');

        try {
            $this->assertSame('Hello Thuan', PromptTemplate::fromFile($path)->render(['ten' => 'Thuan']));
        } finally {
            unlink($path);
        }
    }

    public function test_bao_loi_khi_thieu_file_mau(): void
    {
        $this->expectException(AIException::class);
        $this->expectExceptionMessage('Prompt template file not found');

        PromptTemplate::fromFile('/khong/co/that.txt');
    }

    public function test_dung_mau_truc_tiep_trong_chat_client(): void
    {
        $model = new FakeChatModel([new ChatResponse('xong')]);

        (new ChatClient($model))
            ->template('You are {cong_ty}\'s assistant.', ['cong_ty' => 'OneGuide'], Role::System)
            ->template('{ma_tour} tour summary.', ['ma_tour' => 'T123'])
            ->call();

        $messages = $model->received[0]->messages();
        $this->assertSame('You are OneGuide\'s assistant.', $messages[0]->content);
        $this->assertSame('Summary of tour T123.', $messages[1]->content);
    }
}
