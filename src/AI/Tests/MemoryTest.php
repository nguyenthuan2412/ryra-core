<?php

namespace Ryra\Core\AI\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\AI\Memory\MessageWindowChatMemory;
use Ryra\Core\AI\Memory\Repository\InMemoryChatMemoryRepository;
use Ryra\Core\AI\Message\AssistantMessage;
use Ryra\Core\AI\Message\MessageFactory;
use Ryra\Core\AI\Message\Role;
use Ryra\Core\AI\Message\SystemMessage;
use Ryra\Core\AI\Message\ToolResultMessage;
use Ryra\Core\AI\Message\UserMessage;
use Ryra\Core\AI\Response\ToolCall;

class MemoryTest extends TestCase
{
    protected function memory(int $max = 20): MessageWindowChatMemory
    {
        return new MessageWindowChatMemory(new InMemoryChatMemoryRepository(), $max);
    }

    public function test_luu_va_doc_lai_lich_su(): void
    {
        $memory = $this->memory();

        $memory->add('c1', new UserMessage('Hi'), new AssistantMessage('Hello'));

        $messages = $memory->messages('c1');
        $this->assertCount(2, $messages);
        $this->assertSame('Hi', $messages[0]->content);
    }

    public function test_cat_bot_luot_cu_khi_vuot_cua_so(): void
    {
        $memory = $this->memory(max: 4);

        for ($i = 1; $i <= 5; $i++) {
            $memory->add('c1', new UserMessage("asked {$i}"), new AssistantMessage("replied {$i}"));
        }

        $messages = $memory->messages('c1');

        $this->assertCount(4, $messages);
        // Keep the latest part.
        $this->assertSame('ask 4', $messages[0]->content);
        $this->assertSame('answer 5', $messages[3]->content);
    }

    public function test_luon_giu_lai_chi_dan_he_thong(): void
    {
        $memory = $this->memory(max: 3);

        $memory->add('c1', new SystemMessage('You are a tour assistant'));

        for ($i = 1; $i <= 5; $i++) {
            $memory->add('c1', new UserMessage("asked {$i}"), new AssistantMessage("replied {$i}"));
        }

        $messages = $memory->messages('c1');

        // System is not cut because that is the part that defines the role.
        $this->assertSame(Role::System, $messages[0]->role());
        $this->assertSame('You are a tour assistant', $messages[0]->content);
        $this->assertCount(3, $messages);
    }

    public function test_khong_de_lai_tool_result_mo_coi(): void
    {
        $memory = $this->memory(max: 3);

        $memory->add(
            'c1',
            new UserMessage('weather?'),
            new AssistantMessage('', [new ToolCall('c1', 'get_weather', [])]),
            new ToolResultMessage('c1', 'get_weather', '30 do'),
            new AssistantMessage('30 degrees'),
            new UserMessage('What about tomorrow?'),
        );

        // The window cuts off the assistant's request to call the corresponding tool -> tool_result
        // must also be omitted, otherwise the provider will reject the request.
        foreach ($memory->messages('c1') as $message) {
            $this->assertNotInstanceOf(ToolResultMessage::class, $message);
        }
    }

    public function test_xoa_lich_su(): void
    {
        $memory = $this->memory();
        $memory->add('c1', new UserMessage('Hi'));

        $memory->clear('c1');

        $this->assertSame([], $memory->messages('c1'));
    }

    public function test_moi_hoi_thoai_doc_lap(): void
    {
        $memory = $this->memory();

        $memory->add('a', new UserMessage('by A'));
        $memory->add('b', new UserMessage('by B'));

        $this->assertSame('by A', $memory->messages('a')[0]->content);
        $this->assertSame('by B', $memory->messages('b')[0]->content);
    }

    public function test_bao_loi_khi_cua_so_vo_ly(): void
    {
        $this->expectException(AIException::class);
        $this->expectExceptionMessage('maxMessages');

        new MessageWindowChatMemory(new InMemoryChatMemoryRepository(), 0);
    }

    public function test_dung_lai_message_tu_mang_da_luu(): void
    {
        $original = [
            new SystemMessage('instructions', cacheable: true),
            new UserMessage('question'),
            new AssistantMessage('reply', [new ToolCall('t1', 'get_weather', ['city' => 'Hue'])]),
            new ToolResultMessage('t1', 'get_weather', '30 do', isError: true),
        ];

        // Simulate the life cycle and save it to the DB and then read it back.
        $restored = MessageFactory::fromArrayList(
            array_map(static fn ($message): array => $message->toArray(), $original),
        );

        $this->assertCount(4, $restored);
        $this->assertTrue($restored[0]->cacheable);
        $this->assertSame('Hue', $restored[2]->toolCalls[0]->argument('city'));
        $this->assertSame('t1', $restored[3]->toolCallId);
        $this->assertTrue($restored[3]->isError);
    }

    public function test_bao_loi_khi_role_khong_hop_le(): void
    {
        $this->expectException(AIException::class);
        $this->expectExceptionMessage('Unknown message role');

        MessageFactory::fromArray(['role' => 'khong-ton-tai', 'content' => 'x']);
    }
}
