<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Attributes\Event;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Event\EventDispatcher;
use Ryra\Core\Event\NullDispatcher;

class EventsTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
    }

    protected function tearDown(): void
    {
        Model::unsetEventDispatcher();

        parent::tearDown();
    }

    public function test_set_get_unset_event_dispatcher(): void
    {
        $dispatcher = new EventDispatcher();

        $this->assertNull(Model::getEventDispatcher());

        EventQuietModel::setEventDispatcher($dispatcher);
        $this->assertSame($dispatcher, EventQuietModel::getEventDispatcher());

        EventQuietModel::unsetEventDispatcher();
        $this->assertNull(EventQuietModel::getEventDispatcher());
    }

    public function test_event_name_format(): void
    {
        $this->assertSame(
            'model:'.EventQuietModel::class.'.saving',
            EventQuietModel::eventName('saving'),
        );
    }

    public function test_attribute_event_same_as_hook_runs_once(): void
    {
        Model::setEventDispatcher(new EventDispatcher());

        $model = new EventAttrSameHookModel();
        $model->fire('saving');

        $this->assertSame(1, $model->hookHits);
        $this->assertSame(['saving' => ['onSaving']], EventAttrSameHookModel::metadata()->events);
    }

    public function test_hook_only_event_runs_once(): void
    {
        Model::setEventDispatcher(new EventDispatcher());

        $model = new EventHookOnlyModel();
        $model->fire('saving');

        $this->assertSame(1, $model->hookHits);
        $this->assertSame(['saving' => ['onSaving']], EventHookOnlyModel::metadata()->events);
    }

    public function test_attribute_event_wins_over_legacy_hook(): void
    {
        Model::setEventDispatcher(new EventDispatcher());

        $model = new EventPrecedenceEventModel();
        $model->fire('saving');

        $this->assertSame(1, $model->attributeHits);
        $this->assertSame(0, $model->hookHits);
        $this->assertSame(['saving' => ['handleSaving']], EventPrecedenceEventModel::metadata()->events);
    }

    public function test_protected_event_attribute_is_ignored(): void
    {
        Model::setEventDispatcher(new EventDispatcher());

        $model = new EventProtectedModel();
        $model->fire('saving');

        $this->assertSame([], $model->metadata()->events);
    }

    public function test_dispatcher_listener_receives_model_instance(): void
    {
        $dispatcher = new EventDispatcher();
        $received = [];
        $dispatcher->listen(
            'model:'.EventQuietModel::class.'.saving',
            static function (Model $model) use (&$received): void {
                $received[] = $model;
            },
        );

        Model::setEventDispatcher($dispatcher);

        $model = new EventQuietModel();
        $model->fire('saving');

        $this->assertSame([$model], $received);
    }

    public function test_events_are_registered_when_dispatcher_is_set_after_metadata_build(): void
    {
        $model = new EventQuietModel();
        $model->fire('creating'); // metadata built while dispatcher is null

        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);

        $model->fire('saving');

        $this->assertSame(1, $model->attributeHits);
    }

    public function test_setting_same_dispatcher_twice_does_not_duplicate_listeners(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);
        Model::setEventDispatcher($dispatcher);

        $model = new EventQuietModel();
        $model->fire('saving');

        $this->assertSame(1, $model->attributeHits);
        $this->assertCount(
            1,
            $dispatcher->getListenersForEvent('model:'.EventQuietModel::class.'.saving'),
        );
    }

    public function test_flushing_metadata_does_not_remove_user_listeners_on_a_new_dispatcher(): void
    {
        // Wire model events on a first dispatcher, then flush and drop it so
        // PHP is free to reuse its object id for the next dispatcher.
        Model::setEventDispatcher(new EventDispatcher());
        (new EventQuietModel())->fire('saving');
        Model::flushMetadata();
        Model::unsetEventDispatcher();
        gc_collect_cycles();

        $dispatcher = new EventDispatcher();
        $userHits = 0;
        $dispatcher->listen(
            EventQuietModel::eventName('saving'),
            static function () use (&$userHits): void {
                $userHits++;
            },
        );
        Model::setEventDispatcher($dispatcher);

        $model = new EventQuietModel();
        $model->fire('saving');

        $this->assertSame(1, $userHits);
        $this->assertSame(1, $model->attributeHits);
    }

    public function test_flushing_metadata_does_not_duplicate_model_listeners(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);

        (new EventQuietModel())->fire('saving');
        Model::flushMetadata();
        Model::setEventDispatcher($dispatcher);

        $model = new EventQuietModel();
        $model->fire('saving');

        $this->assertSame(1, $model->attributeHits);
        $this->assertCount(1, $dispatcher->getListenersForEvent(EventQuietModel::eventName('saving')));
    }

    public function test_each_dispatcher_gets_its_own_model_listeners(): void
    {
        $first = new EventDispatcher();
        $second = new EventDispatcher();

        Model::setEventDispatcher($first);
        (new EventQuietModel())->fire('saving');
        Model::setEventDispatcher($second);

        $model = new EventQuietModel();
        $model->fire('saving');

        $this->assertSame(1, $model->attributeHits);
        $this->assertCount(1, $first->getListenersForEvent(EventQuietModel::eventName('saving')));
        $this->assertCount(1, $second->getListenersForEvent(EventQuietModel::eventName('saving')));
    }

    public function test_without_events_is_per_instance_and_restores_dispatcher(): void
    {
        Model::setEventDispatcher(new EventDispatcher());

        $first = new EventQuietModel();
        $second = new EventQuietModel();

        $first->withoutEvents(function () use ($first): void {
            $first->fire('saving');
        });
        $this->assertSame(0, $first->attributeHits);

        $second->fire('saving');
        $this->assertSame(1, $second->attributeHits);

        $first->fire('saving');
        $this->assertSame(1, $first->attributeHits);
    }

    public function test_save_quietly_and_delete_quietly_suppress_events(): void
    {
        $dispatcher = new EventDispatcher();
        $fired = ['saving' => 0, 'saved' => 0, 'deleting' => 0, 'deleted' => 0];

        foreach (array_keys($fired) as $event) {
            $dispatcher->listen(
                'model:'.EventQuietModel::class.'.'.$event,
                static function () use (&$fired, $event): void {
                    $fired[$event]++;
                },
            );
        }

        Model::setEventDispatcher($dispatcher);

        $model = EventQuietModel::create(['name' => 'Alice']);
        $this->assertSame(1, $fired['saving']);
        $this->assertSame(1, $fired['saved']);

        $model->saveQuietly();
        $this->assertSame(1, $fired['saving']);
        $this->assertSame(1, $fired['saved']);

        $model->deleteQuietly();
        $this->assertSame(0, $fired['deleting']);
        $this->assertSame(0, $fired['deleted']);

        $model->save();
        $this->assertSame(2, $fired['saving']);
    }

    public function test_retrieved_event_fires_when_listener_exists(): void
    {
        $model = EventQuietModel::create(['name' => 'Alice']);

        $dispatcher = new EventDispatcher();
        $hits = 0;
        $dispatcher->listen(
            'model:'.EventQuietModel::class.'.retrieved',
            static function () use (&$hits): void {
                $hits++;
            },
        );

        Model::setEventDispatcher($dispatcher);

        $found = EventQuietModel::find($model->getKey());

        $this->assertInstanceOf(EventQuietModel::class, $found);
        $this->assertSame(1, $hits);
    }

    public function test_unset_dispatcher_falls_back_to_null_dispatcher(): void
    {
        Model::unsetEventDispatcher();

        $model = new EventQuietModel();
        $model->fire('saving');

        $this->assertSame(0, $model->attributeHits);

        $model->withoutEvents(function () use ($model): void {
            $model->fire('saving');
        });

        $this->assertSame(0, $model->attributeHits);
    }

    public function test_without_events_restores_boot_state(): void
    {
        $dispatcher = new EventDispatcher();
        Model::setEventDispatcher($dispatcher);

        $model = new EventQuietModel();
        $model->withoutEvents(function () use ($model): void {
            $model->fire('saving');
        });

        $model->fire('saving');

        $this->assertSame(1, $model->attributeHits);
    }
}

#[Table('users')]
#[Fillable(['name'])]
class EventAttrSameHookModel extends Model
{
    public int $hookHits = 0;

    #[Event('saving')]
    public function onSaving(): void
    {
        $this->hookHits++;
    }

    public function fire(string $event): void
    {
        $this->fireModelEvent($event);
    }
}

#[Table('users')]
#[Fillable(['name'])]
class EventHookOnlyModel extends Model
{
    public int $hookHits = 0;

    public function onSaving(): void
    {
        $this->hookHits++;
    }

    public function fire(string $event): void
    {
        $this->fireModelEvent($event);
    }
}

#[Table('users')]
#[Fillable(['name'])]
class EventPrecedenceEventModel extends Model
{
    public int $attributeHits = 0;

    public int $hookHits = 0;

    #[Event('saving')]
    public function handleSaving(): void
    {
        $this->attributeHits++;
    }

    public function onSaving(): void
    {
        $this->hookHits++;
    }

    public function fire(string $event): void
    {
        $this->fireModelEvent($event);
    }
}

#[Table('users')]
#[Fillable(['name'])]
class EventProtectedModel extends Model
{
    public int $hits = 0;

    #[Event('saving')]
    protected function handleSaving(): void
    {
        $this->hits++;
    }

    public function fire(string $event): void
    {
        $this->fireModelEvent($event);
    }
}

#[Table('users')]
#[Fillable(['name'])]
class EventQuietModel extends Model
{
    public int $attributeHits = 0;

    #[Event('saving')]
    public function handleSaving(): void
    {
        $this->attributeHits++;
    }

    public function fire(string $event): void
    {
        $this->fireModelEvent($event);
    }
}
