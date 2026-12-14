<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Database\Attributes\Fillable;
use Ryra\Core\Database\Attributes\Table;
use Ryra\Core\Database\DB;
use Ryra\Core\Database\Model;
use Ryra\Core\Database\Relations\HasMany;
use Ryra\Core\Database\Relations\HasManyThrough;
use Ryra\Core\Database\Relations\HasOneThrough;
use Ryra\Core\Database\Relations\BelongsTo;
use Ryra\Core\Database\Relations\BelongsToMany;
use Ryra\Core\Database\Relations\MorphMany;
use Ryra\Core\Database\Relations\MorphOne;
use Ryra\Core\Database\Relations\MorphTo;

class RelationsAdvancedTest extends DatabaseTestCase
{
    protected function createSchema(): void
    {
        DB::statement('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE books (id INTEGER PRIMARY KEY, author_id INTEGER, title TEXT)');
        DB::statement('CREATE TABLE reviews (id INTEGER PRIMARY KEY, book_id INTEGER, body TEXT)');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement(
            'CREATE TABLE avatars ('
            .'id INTEGER PRIMARY KEY, imageable_id INTEGER, imageable_type TEXT, url TEXT)'
        );
        DB::statement('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement(
            'CREATE TABLE taggables ('
            .'tag_id INTEGER, taggable_id INTEGER, taggable_type TEXT)'
        );
    }

    private function seed(): void
    {
        DB::table('authors')->insert([
            ['id' => 1, 'name' => 'Author One'],
            ['id' => 2, 'name' => 'Author Two'],
        ]);
        DB::table('books')->insert([
            ['id' => 1, 'author_id' => 1, 'title' => 'Book A'],
            ['id' => 2, 'author_id' => 1, 'title' => 'Book B'],
            ['id' => 3, 'author_id' => 2, 'title' => 'Book C'],
        ]);
        DB::table('reviews')->insert([
            ['id' => 1, 'book_id' => 1, 'body' => 'R1'],
            ['id' => 2, 'book_id' => 1, 'body' => 'R2'],
            ['id' => 3, 'book_id' => 2, 'body' => 'R3'],
            ['id' => 4, 'book_id' => 3, 'body' => 'R4'],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Owner'],
        ]);
        DB::table('avatars')->insert([
            [
                'id' => 1,
                'imageable_id' => 1,
                'imageable_type' => MorphOwner::class,
                'url' => 'avatar.png',
            ],
        ]);
        DB::table('tags')->insert([
            ['id' => 1, 'name' => 'php'],
            ['id' => 2, 'name' => 'sql'],
        ]);
        DB::table('taggables')->insert([
            ['tag_id' => 1, 'taggable_id' => 1, 'taggable_type' => MorphOwner::class],
            ['tag_id' => 2, 'taggable_id' => 1, 'taggable_type' => MorphOwner::class],
        ]);
    }

    public function test_has_many_through_lazy_and_eager(): void
    {
        $this->seed();

        $author = Author::find(1);
        $reviews = $author->reviews;

        $this->assertCount(3, $reviews);
        $this->assertSame('R1', $reviews[0]->body);
        $this->assertNotNull($reviews[0]->pivot['laravel_through_key'] ?? null);

        $relation = $author->reviews();
        $this->assertInstanceOf(HasManyThrough::class, $relation);
        $this->assertSame('books', $relation->getThroughTable());
        $this->assertSame('author_id', $relation->getFirstKey());
        $this->assertSame('book_id', $relation->getSecondKey());
        $this->assertSame('id', $relation->getSecondLocalKey());
        $this->assertSame('reviews', $relation->getRelatedTable());

        $authors = Author::with('reviews')->orderBy('id')->get();
        $this->assertCount(3, $authors[0]->reviews);
        $this->assertCount(1, $authors[1]->reviews);
    }

    public function test_has_one_through_lazy_and_eager(): void
    {
        $this->seed();

        $author = Author::find(1);
        $review = $author->firstReview;

        $this->assertInstanceOf(Review::class, $review);
        $this->assertSame('R1', $review->body);
        $this->assertInstanceOf(HasOneThrough::class, $author->firstReview());

        $authors = Author::with('firstReview')->orderBy('id')->get();
        $this->assertSame('R1', $authors[0]->firstReview->body);
        $this->assertSame('R4', $authors[1]->firstReview->body);
    }

    public function test_morph_one_lazy_and_eager(): void
    {
        $this->seed();

        $owner = MorphOwner::find(1);
        $avatar = $owner->avatar;

        $this->assertInstanceOf(Avatar::class, $avatar);
        $this->assertSame('avatar.png', $avatar->url);
        $this->assertInstanceOf(MorphOne::class, $owner->avatar());

        $owners = MorphOwner::with('avatar')->get();
        $this->assertInstanceOf(Avatar::class, $owners[0]->avatar);
        $this->assertSame('avatar.png', $owners[0]->avatar->url);
    }

    public function test_morph_to_with_custom_owner(): void
    {
        $this->seed();

        $avatar = Avatar::find(1);
        $owner = $avatar->imageable;

        $this->assertInstanceOf(MorphOwner::class, $owner);
        $this->assertSame('Owner', $owner->name);
        $this->assertInstanceOf(MorphTo::class, $avatar->imageable());
    }

    public function test_morph_to_many(): void
    {
        $this->seed();

        $owner = MorphOwner::find(1);
        $tags = $owner->tags;

        $this->assertInstanceOf(\Ryra\Core\Database\Collection::class, $tags);
        $this->assertCount(2, $tags);
        $this->assertSame('php', $tags[0]->name);

        $relation = $owner->tags();
        $this->assertInstanceOf(BelongsToMany::class, $relation);
        $this->assertSame('taggables', $relation->getPivotTable());
        $this->assertSame('taggable_id', $relation->getForeignPivotKey());
        $this->assertSame('tag_id', $relation->getRelatedPivotKey());

        $eager = MorphOwner::with('tags')->get();
        $this->assertCount(2, $eager[0]->tags);
    }

    public function test_relations_between_fixtures_are_configured(): void
    {
        $this->seed();

        $book = Book::find(1);
        $this->assertInstanceOf(HasMany::class, $book->reviews());
        $this->assertInstanceOf(BelongsTo::class, $book->author());
        $this->assertCount(2, $book->reviews);
        $this->assertSame('Author One', $book->author->name);

        $author = Author::find(1);
        $this->assertInstanceOf(HasMany::class, $author->books());
        $this->assertCount(2, $author->books);
        $this->assertInstanceOf(MorphMany::class, $author->morphMany(Avatar::class, 'imageable'));
    }
}

#[Table('authors')]
#[Fillable(['name'])]
class Author extends Model
{
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }

    public function reviews(): HasManyThrough
    {
        return $this->hasManyThrough(Review::class, Book::class);
    }

    public function firstReview(): HasOneThrough
    {
        return $this->hasOneThrough(Review::class, Book::class);
    }
}

#[Table('books')]
#[Fillable(['author_id', 'title'])]
class Book extends Model
{
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }
}

#[Table('reviews')]
#[Fillable(['book_id', 'body'])]
class Review extends Model
{
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}

#[Table('users')]
#[Fillable(['name'])]
class MorphOwner extends Model
{
    public function avatar(): MorphOne
    {
        return $this->morphOne(Avatar::class, 'imageable');
    }

    public function tags(): BelongsToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }
}

#[Table('avatars')]
#[Fillable(['imageable_id', 'imageable_type', 'url'])]
class Avatar extends Model
{
    public function imageable(): MorphTo
    {
        return $this->morphTo('imageable');
    }
}

#[Table('tags')]
#[Fillable(['name'])]
class Tag extends Model
{
}
