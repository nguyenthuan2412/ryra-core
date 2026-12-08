<?php

namespace Ryra\Core\AI\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\AI\ChatClient;
use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\AI\Message\Role;
use Ryra\Core\AI\Message\ToolResultMessage;
use Ryra\Core\AI\Response\ChatResponse;
use Ryra\Core\AI\Response\FinishReason;
use Ryra\Core\AI\Response\ToolCall;
use Ryra\Core\AI\Response\Usage;
use Ryra\Core\AI\Tests\Fixtures\FakeChatModel;
use Ryra\Core\AI\Tests\Fixtures\WeatherTools;
use Ryra\Core\AI\Tool\ToolDefinition;

class ChatClientTest extends TestCase
{
    public function test_gui_prompt_don_gian(): void
    {
        $model = new FakeChatModel([new ChatResponse('Hello')]);

        $text = (new ChatClient($model))
            ->system('You are a tour assistant')
            ->user('Hello')
            ->text();

        $this->assertSame('Hello', $text);
        $this->assertCount(2, $model->received[0]->messages());
        $this->assertSame(Role::System, $model->received[0]->messages()[0]->role());
    }

    public function test_tu_dong_chay_tool_roi_hoi_lai_model(): void
    {
        $tools = new WeatherTools();

        $model = new FakeChatModel([
            new ChatResponse(
                '',
                [new ToolCall('call_1', 'get_weather', ['city' => 'Da Nang', 'unit' => 'c'])],
                new Usage(10, 5),
                FinishReason::ToolCalls,
            ),
            new ChatResponse('Da Nang is 30 degrees Celsius', usage: new Usage(20, 8)),
        ]);

        $response = (new ChatClient($model))
            ->user('How is the weather in Da Nang?')
            ->tools([$tools])
            ->call();

        $this->assertSame('Da Nang is 30 degrees Celsius', $response->text);
        $this->assertSame(1, $tools->invocations);

        // The second call must include the tool results.
        $second = $model->received[1]->messages();
        $toolResult = end($second);
        $this->assertInstanceOf(ToolResultMessage::class, $toolResult);
        $this->assertSame('call_1', $toolResult->toolCallId);
        $this->assertStringContainsString('Da Nang: 30 do c', $toolResult->content);

        // Tokens from both turns must be accumulated.
        $this->assertSame(30, $response->usage->inputTokens);
        $this->assertSame(13, $response->usage->outputTokens);
    }

    public function test_loi_trong_tool_duoc_tra_ve_cho_model_thay_vi_nem_ra_ngoai(): void
    {
        $model = new FakeChatModel([
            new ChatResponse('', [new ToolCall('call_1', 'broken_tool', [])], finishReason: FinishReason::ToolCalls),
            new ChatResponse('Sorry, the service is having an error'),
        ]);

        $response = (new ChatClient($model))
            ->user('Weather?')
            ->tools([new WeatherTools()])
            ->call();

        $this->assertSame('Sorry, the service is having an error', $response->text);

        $second = $model->received[1]->messages();
        $toolResult = end($second);
        $this->assertTrue($toolResult->isError);
        $this->assertStringContainsString('The weather service is failing', $toolResult->content);
    }

    public function test_chan_vong_lap_tool_vo_han(): void
    {
        $looping = array_fill(0, 10, new ChatResponse(
            '',
            [new ToolCall('call_1', 'get_weather', ['city' => 'Hue'])],
            finishReason: FinishReason::ToolCalls,
        ));

        $client = (new ChatClient(new FakeChatModel($looping)))
            ->user('Weather?')
            ->tools([new WeatherTools()])
            ->maxToolIterations(3);

        $this->expectException(AIException::class);
        $this->expectExceptionMessage('Tool loop exceeded 3 iterations');

        $client->call();
    }

    public function test_khong_chay_vong_lap_khi_tool_khong_co_handler(): void
    {
        // The tool is handled by the client itself: the lib must return the tool call in its entirety.
        $model = new FakeChatModel([
            new ChatResponse('', [new ToolCall('call_1', 'ui_confirm', [])], finishReason: FinishReason::ToolCalls),
        ]);

        $response = (new ChatClient($model))
            ->user('Delete this cost')
            ->tools([ToolDefinition::make('ui_confirm', 'Ask for confirmation on the interface')])
            ->call();

        $this->assertTrue($response->hasToolCalls());
        $this->assertCount(1, $model->received);
    }

    public function test_giai_ma_json_cua_structured_output(): void
    {
        $model = new FakeChatModel([new ChatResponse('```json' . PHP_EOL . '{"total": 15000}' . PHP_EOL . '```')]);

        $data = (new ChatClient($model))
            ->user('Total cost?')
            ->schema(['type' => 'object', 'properties' => ['total' => ['type' => 'integer']]])
            ->json();

        // Models sometimes still wrap markdown, lib must be peelable.
        $this->assertSame(['total' => 15000], $data);
    }
}
