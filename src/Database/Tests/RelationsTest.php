<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Collection;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Database\Relations\HasOne;
use Ryra\Core\Database\Relations\MorphMany;
use Ryra\Core\Database\Relations\MorphTo;
use Ryra\Core\Database\Tests\Fixtures\Comment;
use Ryra\Core\Database\Tests\Fixtures\Post;
use Ryra\Core\Database\Tests\Fixtures\Profile;
use Ryra\Core\Database\Tests\Fixtures\Role;
use Ryra\Core\Database\Tests\Fixtures\User;

class RelationsTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        $this->createTable('users', ['id' => 'id', 'name' => 'string', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'deleted_at' => 'datetime']);
        $this->createTable('posts', ['id' => 'id', 'user_id' => 'int', 'title' => 'string', 'body' => 'text', 'created_at' => 'datetime', 'updated_at' => 'datetime']);
        $this->createTable('profiles', ['id' => 'id', 'user_id' => 'int', 'bio' => 'text']);
        $this->createTable('roles', ['id' => 'id', 'name' => 'string']);
        $this->createTable('role_user', ['user_id' => 'int', 'role_id' => 'int', 'created_at' => 'datetime']);
        $this->createTable('comments', ['id' => 'id', 'commentable_id' => 'int', 'commentable_type' => 'string', 'body' => 'text']);
    }

    private function seed(): void
    {
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
            ['id' => 3, 'name' => 'Carol'],
        ]);
        DB::table('profiles')->insert([
            ['id' => 1, 'user_id' => 1, 'bio' => 'Bio Alice'],
        ]);
        DB::table('posts')->insert([
            ['id' => 1, 'user_id' => 1, 'title' => 'Hello'],
            ['id' => 2, 'user_id' => 1, 'title' => 'World'],
            ['id' => 3, 'user_id' => 2, 'title' => 'PHP'],
        ]);
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'admin'],
            ['id' => 2, 'name' => 'user'],
        ]);
        DB::table('role_user')->insert([
            ['user_id' => 1, 'role_id' => 1, 'created_at' => '2024-01-01 00:00:00'],
            ['user_id' => 1, 'role_id' => 2, 'created_at' => '2024-01-02 00:00:00'],
        ]);
        DB::table('comments')->insert([
            ['id' => 1, 'commentable_id' => 1, 'commentable_type' => User::class, 'body' => 'user comment'],
            ['id' => 2, 'commentable_id' => 1, 'commentable_type' => Post::class, 'body' => 'post comment'],
        ]);
    }

    public function test_has_many_lazy_and_eager(): void
    {
        $this->seed();

        $alice = User::find(1);
        $posts = $alice->posts;

        $this->assertInstanceOf(Collection::class, $posts);
        $this->assertCount(2, $posts);
        $this->assertTrue($alice->relationLoaded('posts'));
        $this->assertSame('Hello', $posts[0]->title);

        $users = User::with('posts')->orderBy('id')->get();

        $this->assertCount(2, $users[0]->posts);
        $this->assertCount(1, $users[1]->posts);
        $this->assertCount(0, $users[2]->posts);
        $this->assertTrue($users[0]->relationLoaded('posts'));

        $relation = $alice->posts();
        $this->assertInstanceOf(HasMany::class, $relation);
        $this->assertSame($alice, $relation->getParent());
        $this->assertSame('posts.user_id', $relation->getForeignKey());
        $this->assertSame('id', $relation->getLocalKey());
    }

    public function test_has_one_lazy_and_eager(): void
    {
        $this->seed();

        $alice = User::find(1);
        $this->assertInstanceOf(Profile::class, $alice->profile);
        $this->assertSame('Bio Alice', $alice->profile->bio);

        $users = User::with('profile')->orderBy('id')->get();

        $this->assertInstanceOf(Profile::class, $users[0]->profile);
        $this->assertNull($users[1]->profile);
        $this->assertInstanceOf(HasOne::class, $alice->profile());
    }

    public function test_belongs_to_lazy_and_eager(): void
    {
        $this->seed();

        $post = Post::find(1);
        $this->assertInstanceOf(User::class, $post->user);
        $this->assertSame('Alice', $post->user->name);

        $posts = Post::with('user')->orderBy('id')->get();
        $this->assertSame('Alice', $posts[0]->user->name);
        $this->assertSame('Bob', $posts[2]->user->name);
        $this->assertInstanceOf(BelongsTo::class, $post->user());
    }

    public function test_belongs_to_many_lazy_eager_pivot_attach_detach_sync(): void
    {
        $this->seed();

        $alice = User::find(1);
        $roles = $alice->roles;

        $this->assertInstanceOf(Collection::class, $roles);
        $this->assertCount(2, $roles);
        $this->assertSame('admin', $roles[0]->name);
        $this->assertSame(1, $roles[0]->pivot['role_id']);

        $withPivot = $alice->roles()->withPivot('created_at')->getResults($alice);
        $this->assertSame('2024-01-01 00:00:00', $withPivot[0]->pivot['created_at']);

        $eager = User::with('roles')->orderBy('id')->get();
        $this->assertCount(2, $eager[0]->roles);
        $this->assertCount(0, $eager[1]->roles);

        $relation = $alice->roles();
        $this->assertInstanceOf(BelongsToMany::class, $relation);
        $this->assertSame('role_user', $relation->getPivotTable());
        $this->assertSame('user_id', $relation->getForeignPivotKey());
        $this->assertSame('role_id', $relation->getRelatedPivotKey());
        $this->assertSame('id', $relation->getParentKey());
        $this->assertSame('id', $relation->getRelatedKey());

        $bob = User::find(2);
        $bob->roles()->attach(1, ['created_at' => '2024-02-01 00:00:00']);
        $this->assertSame(1, $bob->roles()->getResults($bob)->count());

        $bob->roles()->sync([2]);
        $this->assertSame(['user'], $bob->roles()->getResults($bob)->pluck('name')->all());

        $bob->roles()->detach(2);
        $this->assertSame(0, $bob->roles()->getResults($bob)->count());
    }

    public function test_morph_many_and_morph_to_lazy_and_eager(): void
    {
        $this->seed();

        $alice = User::find(1);
        $this->assertCount(1, $alice->comments);
        $this->assertSame('user comment', $alice->comments[0]->body);

        $post = Post::find(1);
        $this->assertCount(1, $post->comments);
        $this->assertSame('post comment', $post->comments[0]->body);

        $users = User::with('comments')->orderBy('id')->get();
        $this->assertCount(1, $users[0]->comments);
        $this->assertCount(0, $users[1]->comments);

        $comment = Comment::find(1);
        $this->assertInstanceOf(User::class, $comment->commentable);
        $this->assertSame('Alice', $comment->commentable->name);

        $postComment = Comment::find(2);
        $this->assertInstanceOf(Post::class, $postComment->commentable);
        $this->assertSame('Hello', $postComment->commentable->title);

        $comments = Comment::with('commentable')->orderBy('id')->get();
        $this->assertInstanceOf(User::class, $comments[0]->commentable);
        $this->assertInstanceOf(Post::class, $comments[1]->commentable);

        $this->assertInstanceOf(MorphMany::class, $alice->comments());
        $this->assertInstanceOf(MorphTo::class, $comment->commentable());
    }

    public function test_nested_eager_loading(): void
    {
        $this->seed();

        $users = User::with(['posts.comments'])->orderBy('id')->get();

        $this->assertCount(2, $users[0]->posts);
        $this->assertTrue($users[0]->posts[0]->relationLoaded('comments'));
        $this->assertCount(1, $users[0]->posts[0]->comments);
        $this->assertSame('post comment', $users[0]->posts[0]->comments[0]->body);
    }

    public function test_relation_helpers_on_model(): void
    {
        $this->seed();

        $user = User::find(1);
        $this->assertFalse($user->relationLoaded('posts'));

        $user->setRelation('custom', 'value');
        $this->assertTrue($user->relationLoaded('custom'));
        $this->assertSame('value', $user->getRelation('custom'));
        $this->assertSame(['custom' => 'value'], $user->getRelations());

        $user->unsetRelation('custom');
        $this->assertFalse($user->relationLoaded('custom'));
        $this->assertNull($user->getRelation('custom'));

        $this->assertInstanceOf(HasMany::class, $user->getRelationForEagerLoad('posts'));
    }

    public function test_relation_not_found_exception(): void
    {
        $this->seed();

        $this->expectException(\Ryra\Core\Database\Exceptions\RelationNotFoundException::class);

        $this->expectExceptionMessage('must return a Relation instance');
        $user = User::find(1);
        $user->getRelationForEagerLoad('getTable');
    }
}
