<?php

use DuncanMcClean\GuestEntries\Events\GuestEntryCreated;
use DuncanMcClean\GuestEntries\Events\GuestEntryDeleted;
use DuncanMcClean\GuestEntries\Events\GuestEntryUpdated;
use DuncanMcClean\GuestEntries\Tests\Fixtures\FirstCustomStoreRequest;
use DuncanMcClean\GuestEntries\Tests\Fixtures\FirstCustomUpdateRequest;
use DuncanMcClean\GuestEntries\Tests\Fixtures\NotAFormRequest;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\TestTime\TestTime;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Structures\CollectionStructure;

use function PHPUnit\Framework\assertCount;

beforeEach(function () {
    File::deleteDirectory(app('stache')->store('entries')->directory());
    File::deleteDirectory(app('stache')->store('collection-trees')->directory());
    File::deleteDirectory(resource_path('blueprints'));

    Gate::define('manage-entries', fn (?Authenticatable $user) => true);

    Blueprint::make('comments')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'name', 'field' => ['type' => 'text']],
    ]])->save();

    Blueprint::make('albums')->setNamespace('collections.albums')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'name', 'field' => ['type' => 'text']],
        ['handle' => 'artist', 'field' => ['type' => 'text']],
        ['handle' => 'record_label', 'field' => ['type' => 'text']],
    ]])->save();

    $this->app['config']->set('guest-entries.forms', [
        'create_comments' => [
            'action' => 'create',
            'collection' => 'comments',
            'fields' => ['title', 'name', 'slug', 'date', 'attachment', 'attachments', 'blocks', 'rows', 'things', 'products', 'event_dates', 'published_on', 'rating'],
        ],
        'update_albums' => [
            'action' => 'update',
            'collection' => 'albums',
            'authorize' => 'manage-entries',
            'fields' => ['title', 'name', 'artist', 'record_label', 'slug', 'date', 'attachment', 'attachments', 'things', 'category', 'tour_dates', 'tracks'],
        ],
        'delete_albums' => ['action' => 'delete', 'collection' => 'albums', 'authorize' => 'manage-entries'],
    ]);
});

it('can store entry', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
});

it('can store entry where slug is generated from title', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is fantastic',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is fantastic');
    $this->assertSame($entry->slug(), 'this-is-fantastic');
});

it('can store entry when collection has title format', function () {
    Collection::make('comments')->titleFormats(['default' => 'BLAH {{ name }}'])->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'name' => 'So, I was sitting there and somebody came up to me and I asked them something.',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'),
        'BLAH So, I was sitting there and somebody came up to me and I asked them something.');
    $this->assertSame($entry->slug(),
        'blah-so-i-was-sitting-there-and-somebody-came-up-to-me-and-i-asked-them-something');
});

it('can store entry with duplicate slug', function () {
    Collection::make('comments')->save();
    Entry::make()->collection('comments')->slug('this-is-fantastic')->data(['title' => 'This is fantastic'])->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is fantastic',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is fantastic');
    $this->assertSame($entry->slug(), 'this-is-fantastic-1');
});

it('can store entry with a submitted slug that already exists', function () {
    Collection::make('comments')->save();
    Entry::make()->collection('comments')->slug('about')->data(['title' => 'About'])->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'Hijacked',
            'slug' => 'about',
        ])
        ->assertRedirect();

    $this->assertSame('about-1', Entry::query()->where('title', 'Hijacked')->first()->slug());
});

it('can store entry with a submitted slug that already exists in a structured collection', function () {
    $collection = tap(Collection::make('comments')->structure((new CollectionStructure)->expectsRoot(true)))->save();

    Entry::make()->collection('comments')->id('home')->slug('home')->data(['title' => 'Home'])->save();
    Entry::make()->collection('comments')->id('about')->slug('about')->data(['title' => 'About'])->save();

    $collection->structure()->in('default')->tree([['entry' => 'home'], ['entry' => 'about']])->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'Hijacked',
            'slug' => 'about',
        ])
        ->assertRedirect();

    $this->assertSame('about-1', Entry::query()->where('title', 'Hijacked')->first()->slug());
});

it('can store entry with an array slug', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => ['a'],
        ])
        ->assertRedirect();

    $this->assertSame('this-is-great', Entry::all()->last()->slug());
});

it('cant store entry with an array title', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => ['a'],
        ])
        ->assertSessionHasErrors('title');

    $this->assertNull(Entry::all()->last());
});

it('can store entry with duplicate slug with different parent', function () {
    $collection = tap(Collection::make('comments')->structure((new CollectionStructure)->expectsRoot(true)))->save();

    $one = tap(Entry::make()->collection('comments')->id('one')->slug('one'))->save();
    $two = tap(Entry::make()->collection('comments')->id('two')->slug('two'))->save();
    Entry::make()->collection('comments')->id('fantastic-one')->slug('this-is-fantastic')->save();

    $tree = $collection->structure()->in('default');

    $tree->tree([
        ['entry' => 'one'],
        [
            'entry' => 'two', 'children' => [
                ['entry' => 'fantastic-one'],
            ],
        ],
    ])->save(0);

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is fantastic',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is fantastic');
    $this->assertSame($entry->slug(), 'this-is-fantastic');
});

it('can store entry in an ordered collection', function () {
    $collection = tap(Collection::make('comments')
        ->structure((new CollectionStructure)->expectsRoot(true))
        ->routes('/comments/{slug}')
    )->save();

    Entry::make()->collection('comments')->id('one')->slug('one')->save();
    Entry::make()->collection('comments')->id('two')->slug('two')->save();

    $tree = $collection->structure()->in('default');

    $tree->tree([
        ['entry' => 'one'],
        ['entry' => 'two'],
    ])->save(0);

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'Three',
            'slug' => 'three',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'Three');
    $this->assertSame($entry->slug(), 'three');

    $this->assertEquals([
        ['entry' => 'one'],
        ['entry' => 'two'],
        ['entry' => $entry->id()],
    ], $collection->structure()->in('default')->tree());

    $this->assertNotNull(Entry::query()->where('uri', '/comments/three')->first());
});

it('can store entry with custom form request', function () {
    Config::set('guest-entries.forms.create_comments.request', FirstCustomStoreRequest::class);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('description');
});

it('cant store entry with a request class that is not a form request', function () {
    Config::set('guest-entries.forms.create_comments.request', NotAFormRequest::class);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            '_redirect' => '/thanks',
            '_error_redirect' => '/error',
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertServerError();

    $this->assertFalse(NotAFormRequest::$instantiated);
    $this->assertNull(Entry::all()->last());
});

it('cant store entry using a form that hasnt been configured', function () {
    Collection::make('smth')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_smth'), [
            'title' => 'Whatever',
            'slug' => 'whatever',
        ])
        ->assertNotFound();

    $entry = Entry::all()->last();

    $this->assertNull($entry);
});

it('cant store entry using a form for a different action', function () {
    Collection::make('albums')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'update_albums'), [
            'title' => 'Whatever',
        ])
        ->assertNotFound();

    $this->assertNull(Entry::all()->last());
});

it('cant store entry as a guest when the form requires authentication', function () {
    Config::set('guest-entries.forms.create_comments.auth', true);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
        ])
        ->assertForbidden();

    $this->assertNull(Entry::all()->last());
});

it('can store entry as a logged in user when the form requires authentication', function () {
    Config::set('guest-entries.forms.create_comments.auth', true);

    Collection::make('comments')->save();

    $this
        ->actingAs(User::make()->email('guest@example.com')->save())
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
        ])
        ->assertRedirect();

    $this->assertSame('This is great', Entry::all()->last()->get('title'));
});

it('can store entry and user is redirected', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            '_redirect' => '/bobs-your-uncle',
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect('/bobs-your-uncle');

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
});

it('can store entry and user is redirected to an internal url', function (string $redirect) {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            '_redirect' => $redirect,
            '_error_redirect' => '/error',
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect($redirect);

    $this->assertNotNull(Entry::all()->last());
})->with([
    'relative path' => '/bobs-your-uncle',
    'relative path with query string' => '/bobs-your-uncle?foo=bar',
    'absolute url on the same host' => 'http://localhost/bobs-your-uncle',
]);

it('can store entry but user is not redirected to an external url', function (string $redirect) {
    Collection::make('comments')->save();

    $this
        ->from('/comments/create')
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            '_redirect' => $redirect,
            '_error_redirect' => '/error',
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect('/comments/create');

    $this->assertNotNull(Entry::all()->last());
})->with([
    'absolute url' => 'https://example.com',
    'protocol relative url' => '//example.com',
    'javascript url' => 'javascript:alert(1)',
]);

it('cant store entry and user is not redirected to an external error url', function () {
    Config::set('guest-entries.forms.create_comments.request', FirstCustomStoreRequest::class);

    Collection::make('comments')->save();

    $this
        ->from('/comments/create')
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            '_redirect' => '/thanks',
            '_error_redirect' => 'https://example.com',
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect('/comments/create')
        ->assertSessionHasErrors('description');
});

it('can store entry and ensure ignored parameters are not saved', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            '_redirect' => '/whatever',
            '_error_redirect' => '/whatever-else',
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertNull($entry->get('_collection'));
    $this->assertNull($entry->get('_redirect'));
    $this->assertNull($entry->get('_error_redirect'));
});

it('can store entry and ensure reserved parameters are not saved', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'id' => 'hijacked-id',
            'origin' => 'some-other-entry',
            'blueprint' => 'some-other-blueprint',
            'template' => 'some-template',
            'layout' => 'some-layout',
            'redirect' => 'https://evil.example',
            'protect' => 'password',
            'author' => 'some-user',
            'order' => 1,
            'updated_by' => 'some-user',
            'updated_at' => 1234567890,
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertNotSame('hijacked-id', $entry->id());
    $this->assertNull(Entry::find('hijacked-id'));
    $this->assertSame($entry->get('title'), 'This is great');

    $this->assertNull($entry->get('origin'));
    $this->assertNull($entry->get('blueprint'));
    $this->assertNull($entry->get('template'));
    $this->assertNull($entry->get('layout'));
    $this->assertNull($entry->get('redirect'));
    $this->assertNull($entry->redirectUrl());
    $this->assertNull($entry->get('protect'));
    $this->assertNull($entry->get('author'));
    $this->assertNull($entry->get('order'));
    $this->assertNull($entry->get('updated_by'));
    $this->assertNotSame(1234567890, $entry->get('updated_at'));
});

it('can store entry and ensure reserved parameters are saved when they are fillable fields', function () {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'template',
                            'field' => [
                                'type' => 'template',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Config::set('guest-entries.forms.create_comments.fields', ['title', 'template']);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'template' => 'comments/show',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->get('template'), 'comments/show');
});

it('can store entry and ensure published cant be set by a blueprint field', function () {
    Blueprint::make('comments')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'published', 'field' => ['type' => 'toggle']],
    ]])->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'published' => '1',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertFalse($entry->published());
    $this->assertNull($entry->get('published'));
});

it('can store entry and ensure slug and date are ignored when they arent fillable', function () {
    Config::set('guest-entries.forms.create_comments.fields', ['title']);

    TestTime::freeze('Y-m-d H:i', '2026-11-07 10:00');

    Collection::make('comments')->dated(true)->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'chosen-by-the-user',
            'date' => '1999-01-01',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertSame('this-is-great', $entry->slug());
    $this->assertSame('2026-11-07', $entry->date()->format('Y-m-d'));
});

it('can store entry and ensure only the forms fillable fields are saved', function () {
    Config::set('guest-entries.forms.create_comments.fields', ['title']);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'name' => 'Duncan',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertSame('This is great', $entry->get('title'));
    $this->assertNull($entry->get('name'));
});

it('can store entry and ensure fields that use antlers are not saved', function () {
    Config::set('guest-entries.forms.create_comments.fields', ['title', 'bio']);

    Blueprint::make('comments')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'bio', 'field' => ['type' => 'textarea', 'antlers' => true]],
    ]])->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'bio' => '{{ config:app:name }}',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertSame('This is great', $entry->get('title'));
    $this->assertNull($entry->get('bio'));
});

it('can store entry with the blueprint defined on the form', function () {
    Config::set('guest-entries.forms.create_comments.blueprint', 'reviews');

    Blueprint::make('reviews')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'rating', 'field' => ['type' => 'integer']],
    ]])->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'rating' => 5,
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertSame('reviews', $entry->blueprint()->handle());
    $this->assertSame(5, $entry->get('rating'));
});

it('can store entry and ensure author is the logged in user', function () {
    Blueprint::make('comments')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'author', 'field' => ['type' => 'users', 'max_items' => 1]],
    ]])->save();

    Collection::make('comments')->save();

    $user = User::make()->email('guest@example.com')->save();
    $someoneElse = User::make()->email('someone-else@example.com')->save();

    $this
        ->actingAs($user)
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'author' => $someoneElse->id(),
        ])
        ->assertRedirect();

    $this->assertSame($user->id(), Entry::all()->last()->get('author'));
});

it('can store entry and ensure updated at is set', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
    $this->assertNotNull($entry->get('updated_at'));
});

it('can store entry where collection is date ordered and ensure date is saved', function () {
    TestTime::freeze('Y-m-d H:i', '2021-10-10 11:11');

    Collection::make('comments')->dated(true)->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertStringContainsString('2021-10-10-1111.this-is-great.md', $entry->path());
});

it('can store entry where collection is not date ordered and ensure date is saved', function () {
    TestTime::freeze('Y-m-d H:i', '2021-10-10 11:11');

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'date',
                            'field' => [
                                'mode' => 'single',
                                'time_enabled' => false,
                                'time_required' => false,
                                'earliest_date' => '1900-01-01',
                                'format' => 'Y-m-d',
                                'full_width' => false,
                                'inline' => false,
                                'columns' => 1,
                                'rows' => 1,
                                'display' => 'Date',
                                'type' => 'date',
                                'icon' => 'date',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->dated(false)->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'date' => '2021-12-25',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->get('date'), '2021-12-25');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertStringContainsString('this-is-great.md', $entry->path());
});

it('can store entry and ensure honeypot works if value is empty', function () {
    Config::set('guest-entries.honeypot', 'postcode');

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great2',
            'postcode' => '',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great2');
});

it('can store entry and ensure honeypot works if value is not empty', function () {
    Config::set('guest-entries.honeypot', 'postcode');

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great3',
            'postcode' => 'A12 34B',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNull($entry);
});

it('can store entry when turnstile verification passes', function () {
    Config::set('guest-entries.turnstile.secret_key', 'turnstile-secret');
    Config::set('guest-entries.forms.create_comments.turnstile', true);

    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'cf-turnstile-response' => 'turnstile-token',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->assertSame('This is great', Entry::all()->last()->get('title'));

    Http::assertSent(fn ($request) => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        && $request['secret'] === 'turnstile-secret'
        && $request['response'] === 'turnstile-token');
});

it('cant store entry when turnstile verification fails', function (array $turnstileInput) {
    Config::set('guest-entries.turnstile.secret_key', 'turnstile-secret');
    Config::set('guest-entries.forms.create_comments.turnstile', true);

    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            ...$turnstileInput,
        ])
        ->assertSessionHasErrors('cf-turnstile-response');

    $this->assertNull(Entry::all()->last());
})->with([
    'invalid token' => [['cf-turnstile-response' => 'turnstile-token']],
    'missing token' => [[]],
]);

it('cant update entry when turnstile verification fails', function () {
    Config::set('guest-entries.turnstile.secret_key', 'turnstile-secret');
    Config::set('guest-entries.forms.update_albums.turnstile', true);

    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false])]);

    Collection::make('albums')->save();
    Entry::make()->id('allo-mate-idee')->collection('albums')->slug('allo-mate')->data(['title' => 'Allo Mate!'])->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'title' => 'Allo Mate! (Remastered)',
            'cf-turnstile-response' => 'turnstile-token',
        ])
        ->assertSessionHasErrors('cf-turnstile-response');

    $this->assertSame('Allo Mate!', Entry::find('allo-mate-idee')->get('title'));
});

it('cant delete entry when turnstile verification fails', function () {
    Config::set('guest-entries.turnstile.secret_key', 'turnstile-secret');
    Config::set('guest-entries.forms.delete_albums.turnstile', true);

    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false])]);

    Collection::make('albums')->save();
    Entry::make()->id('allo-mate-idee')->collection('albums')->slug('allo-mate')->data(['title' => 'Allo Mate!'])->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'allo-mate-idee']), [
            'cf-turnstile-response' => 'turnstile-token',
        ])
        ->assertSessionHasErrors('cf-turnstile-response');

    $this->assertNotNull(Entry::find('allo-mate-idee'));
});

it('can store entry and ensure entry is unpublished by default', function () {
    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'published' => '1',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
    $this->assertFalse($entry->published());
});

it('can store entry and ensure published status is set by the form', function () {
    Config::set('guest-entries.forms.create_comments.published', true);

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
    $this->assertTrue($entry->published());
});

it('can store entry and ensure events and dispatched', function () {
    Event::fake();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    Event::assertDispatchedTimes(GuestEntryCreated::class, 1);
});

it('can store entry and date is saved as part of file name if dated collection', function () {
    Collection::make('comments')->dated(true)->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'date' => '2021-06-06',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertStringContainsString('2021-06-06.this-is-great.md', $entry->path());
});

it('cant store entry with an invalid date if dated collection', function ($date) {
    Collection::make('comments')->dated(true)->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'date' => $date,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('date');

    $this->assertNull(Entry::all()->last());
})->with([
    'unparseable string' => ['not-a-date'],
    'array' => [['2021-06-06']],
]);

it('can store entry and ensure file can be uploaded', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'attachment' => UploadedFile::fake()->create('foobar.png'),
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertNotNull($entry->get('attachment'));
    $this->assertIsString($entry->get('attachment'));
});

it('can store entry and with file and ensure folder setting is respected', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                                'folder' => 'foo',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'attachment' => UploadedFile::fake()->create('foobar.png'),
        ])
        ->assertRedirect();

    $this->assertNotNull($entry = Entry::all()->last());

    $this->assertNotNull($entry->get('attachment'));
    $this->assertIsString($entry->get('attachment'));
    $this->assertStringContainsString('foo/', $entry->get('attachment'));
    $this->assertStringContainsString('-foobar.png', $entry->get('attachment'));
});

it('can store entry and with file and ensure dynamic folder is used', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                                'dynamic' => 'slug',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'attachment' => UploadedFile::fake()->create('foobar.png'),
        ])
        ->assertRedirect();

    $this->assertNotNull($entry = Entry::all()->last());

    $this->assertNotNull($entry->get('attachment'));
    $this->assertIsString($entry->get('attachment'));
    $this->assertStringContainsString('this-is-great/', $entry->get('attachment'));
    $this->assertStringContainsString('-foobar.png', $entry->get('attachment'));
});

it('can store entry with file and ensure dynamic slug folder cant be used to write into other folders', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                                'dynamic' => 'slug',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'some/other/../dir',
            'attachment' => UploadedFile::fake()->create('foobar.png'),
        ])
        ->assertRedirect();

    $this->assertNotNull($entry = Entry::all()->last());

    $this->assertStringStartsWith('someotherdir/', $entry->get('attachment'));
    $this->assertStringEndsWith('-foobar.png', $entry->get('attachment'));
});

it('can store entry with file and ensure dynamic author folder is the author id', function () {
    AssetContainer::make('assets')->disk('local')->save();

    $user = User::make()->email('guest@example.com')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                                'dynamic' => 'author',
                            ],
                        ],
                        [
                            'handle' => 'author',
                            'field' => [
                                'type' => 'users',
                                'max_items' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->actingAs($user)
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'attachment' => UploadedFile::fake()->create('foobar.png'),
        ])
        ->assertRedirect();

    $this->assertNotNull($entry = Entry::all()->last());

    $this->assertStringStartsWith($user->id().'/', $entry->get('attachment'));
    $this->assertStringEndsWith('-foobar.png', $entry->get('attachment'));
});

it('can store entry with file and ensure dynamic author folder cant be used to write into other folders', function () {
    Config::set('guest-entries.forms.create_comments.fields', ['title', 'author', 'attachment']);

    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                                'dynamic' => 'author',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'author' => 'some/other/../dir',
            'attachment' => UploadedFile::fake()->create('foobar.png'),
        ])
        ->assertRedirect();

    $this->assertNotNull($entry = Entry::all()->last());

    $this->assertStringNotContainsString('/', $entry->get('attachment'));
    $this->assertStringEndsWith('-foobar.png', $entry->get('attachment'));
});

it('can store entry and ensure uploaded SVG file is sanitized', function (string $filename, ?string $mimeType) {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'attachment' => UploadedFile::fake()->createWithContent($filename,
                '<?xml version="1.0" encoding="UTF-8" standalone="no"?><svg xmlns="http://www.w3.org/2000/svg" width="500" height="500"><script type="text/javascript">alert(`Bad stuff could go in here.`);</script></svg>')
                ->mimeType($mimeType),
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertNotNull($entry->get('attachment'));
    $this->assertIsString($entry->get('attachment'));

    $file = Storage::disk('local')->get($entry->get('attachment'));

    $this->assertStringNotContainsString('<script', $file);
    $this->assertStringNotContainsString('Bad stuff could go in here.', $file);
    $this->assertStringNotContainsString('</script>', $file);
})->with([
    'lowercase extension' => ['foobar.svg', null],
    'uppercase extension' => ['foobar.SVG', null],
    'mixed case extension' => ['foobar.Svg', null],
    'extension with trailing whitespace' => ['foobar.svg ', null],
    'svg mime type' => ['foobar.png', 'image/svg+xml'],
]);

it('cant store an entry when uploading a PHP file', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'attachment' => UploadedFile::fake()->image('foobar.php'),
        ])
        ->assertSessionHasErrors('attachment');

    assertCount(0, Entry::all());

    Storage::disk('local')->assertMissing('assets/foobar.php');
});

it('can store entry and ensure multiple files can be uploaded', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this->withoutExceptionHandling();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'attachments' => [
                UploadedFile::fake()->create('foobar.png'),
                UploadedFile::fake()->create('barfoo.jpg'),
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertNotNull($entry->get('attachments'));
    $this->assertIsArray($entry->get('attachments'));
    $this->assertSame(count($entry->get('attachments')), 2);
});

it('can store entry with one uploaded file and one existing file', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Storage::disk('local')->put('blah-blah-blah.png', '');
    Asset::make()->container('assets')->path('blah-blah-blah.png')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this->withoutExceptionHandling();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'attachments' => [
                UploadedFile::fake()->create('foobar.png'),
                'blah-blah-blah.png',
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertNotNull($entry->get('attachments'));
    $this->assertIsArray($entry->get('attachments'));
    $this->assertSame(count($entry->get('attachments')), 2);

    $this->assertStringContainsString('-foobar.png', $entry->get('attachments')[0]);
    $this->assertStringContainsString('blah-blah-blah.png', $entry->get('attachments')[1]);
});

it('can store entry with an existing file that isnt wrapped in an array', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Storage::disk('local')->put('blah-blah-blah.png', '');
    Asset::make()->container('assets')->path('blah-blah-blah.png')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'type' => 'assets',
                                'container' => 'assets',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', ['handle' => 'create_comments', 'attachments' => 'blah-blah-blah.png']), [
            'title' => 'This is great',
            'attachments' => [UploadedFile::fake()->create('foobar.png')],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertCount(2, $entry->get('attachments'));
    $this->assertStringContainsString('-foobar.png', $entry->get('attachments')[0]);
    $this->assertSame('blah-blah-blah.png', $entry->get('attachments')[1]);
});

it('cant store entry with existing files that arent assets in the fields container', function () {
    AssetContainer::make('assets')->disk('local')->save();
    AssetContainer::make('private')->disk('public')->save();

    Storage::disk('local')->put('blah-blah-blah.png', '');
    Asset::make()->container('assets')->path('blah-blah-blah.png')->save();
    Storage::disk('public')->put('secret.pdf', '');
    Asset::make()->container('private')->path('secret.pdf')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'type' => 'assets',
                                'container' => 'assets',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'attachments' => [
                UploadedFile::fake()->create('foobar.png'),
                'blah-blah-blah.png',
                'secret.pdf',
                'not-an-asset.png',
                ['nested' => 'blah-blah-blah.png'],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertCount(2, $entry->get('attachments'));
    $this->assertStringContainsString('-foobar.png', $entry->get('attachments')[0]);
    $this->assertSame('blah-blah-blah.png', $entry->get('attachments')[1]);
});

it('cant store entry with existing files outside of the fields folder', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Storage::disk('local')->put('foo/blah-blah-blah.png', '');
    Asset::make()->container('assets')->path('foo/blah-blah-blah.png')->save();
    Storage::disk('local')->put('private/secret.pdf', '');
    Asset::make()->container('assets')->path('private/secret.pdf')->save();
    Storage::disk('local')->put('foobar/secret.pdf', '');
    Asset::make()->container('assets')->path('foobar/secret.pdf')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'type' => 'assets',
                                'container' => 'assets',
                                'folder' => 'foo',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'attachments' => [
                UploadedFile::fake()->create('foobar.png'),
                'foo/blah-blah-blah.png',
                'private/secret.pdf',
                'foobar/secret.pdf',
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertCount(2, $entry->get('attachments'));
    $this->assertStringContainsString('foo/', $entry->get('attachments')[0]);
    $this->assertSame('foo/blah-blah-blah.png', $entry->get('attachments')[1]);
});

it('cant store entry with existing files outside of the fields dynamic folder', function (bool $loggedIn) {
    Config::set('guest-entries.forms.create_comments.fields', ['title', 'attachment']);

    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'author', 'field' => ['type' => 'users', 'max_items' => 1]],
        ['handle' => 'attachment', 'field' => ['type' => 'assets', 'container' => 'assets', 'dynamic' => 'author']],
    ]])->save();

    Collection::make('comments')->save();

    Storage::disk('local')->put('alice-id/passport.pdf', 'secret');
    AssetContainer::find('assets')->makeAsset('alice-id/passport.pdf')->save();

    if ($loggedIn) {
        $this->actingAs(User::make()->id('mallory-id')->email('mallory@example.com')->save());
    }

    $this
        ->post(route('statamic.guest-entries.store', ['handle' => 'create_comments', 'attachment' => ['alice-id/passport.pdf']]), [
            'title' => 'This is great',
            'attachment' => [UploadedFile::fake()->create('mine.pdf')],
        ])
        ->assertRedirect();

    $attachment = Entry::all()->last()->get('attachment');

    $this->assertStringEndsWith('-mine.pdf', $attachment);
    $this->assertStringNotContainsString('passport.pdf', $attachment);
})->with([
    'guest' => [false],
    'another user' => [true],
]);

it('cant store entry with existing files from the fields dynamic slug folder', function (array $data) {
    Config::set('guest-entries.forms.create_comments.fields', ['title', 'attachment']);

    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'attachment', 'field' => ['type' => 'assets', 'container' => 'assets', 'dynamic' => 'slug']],
    ]])->save();

    Collection::make('comments')->save();

    Storage::disk('local')->put('alices-entry/passport.pdf', 'secret');
    AssetContainer::find('assets')->makeAsset('alices-entry/passport.pdf')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            ...$data,
            'attachment' => [UploadedFile::fake()->create('mine.pdf'), 'alices-entry/passport.pdf'],
        ])
        ->assertRedirect();

    $attachment = Entry::all()->last()->get('attachment');

    $this->assertStringEndsWith('-mine.pdf', $attachment);
    $this->assertStringNotContainsString('passport.pdf', $attachment);
})->with([
    'slug' => [['title' => 'This is great', 'slug' => 'alices-entry']],
    'title' => [['title' => 'Alices Entry']],
]);

it('can store entry and ensure date is in same format defined in blueprint', function () {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'date',
                            'field' => [
                                'mode' => 'single',
                                'time_enabled' => false,
                                'time_required' => false,
                                'earliest_date' => '1900-01-01',
                                'format' => 'Y',
                                'full_width' => false,
                                'inline' => false,
                                'columns' => 1,
                                'rows' => 1,
                                'display' => 'Date',
                                'type' => 'date',
                                'icon' => 'date',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->dated(false)->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'date' => '2009-06-06',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->get('date'), '2009');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertStringContainsString('this-is-great.md', $entry->path());
});

it('can store entry with date range field', function () {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'event_dates',
                            'field' => [
                                'mode' => 'range',
                                'time_enabled' => false,
                                'time_required' => false,
                                'earliest_date' => '1900-01-01',
                                'format' => 'Y-m-d',
                                'full_width' => false,
                                'inline' => false,
                                'columns' => 1,
                                'rows' => 1,
                                'display' => 'Event Dates',
                                'type' => 'date',
                                'icon' => 'date',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->dated(false)->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'Conference Event',
            'slug' => 'conference-event',
            'event_dates' => [
                'start' => '2024-06-01',
                'end' => '2024-06-03',
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'Conference Event');
    $this->assertSame($entry->slug(), 'conference-event');

    $this->assertIsArray($entry->get('event_dates'));
    $this->assertSame($entry->get('event_dates')['start'], '2024-06-01');
    $this->assertSame($entry->get('event_dates')['end'], '2024-06-03');
});

it('cant store entry with an invalid value for a date field', function ($date) {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'published_on',
                            'field' => [
                                'mode' => 'single',
                                'type' => 'date',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'published_on' => $date,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('published_on');

    $this->assertNull(Entry::all()->last());
})->with([
    'unparseable string' => ['not-a-date'],
    'array' => [['2021-06-06']],
]);

it('cant store entry with an invalid value for a date range field', function () {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'event_dates',
                            'field' => [
                                'mode' => 'range',
                                'type' => 'date',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'Conference Event',
            'slug' => 'conference-event',
            'event_dates' => [
                'start' => '2024-06-01',
                'end' => 'not-a-date',
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('event_dates.end');

    $this->assertNull(Entry::all()->last());
});

it('can store entry and ensure created in correct site by request payload', function () {
    Config::set('statamic.editions.pro', true);
    Config::set('statamic.system.multisite', true);

    Site::setSites([
        'one' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/one',
        ],
        'two' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/two',
        ],
    ]);

    Collection::make('comments')->sites(['one', 'two'])->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'site' => 'one',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
    $this->assertSame($entry->locale(), 'one');
});

it('can store entry and ensure created in correct site by referer', function () {
    Config::set('statamic.editions.pro', true);
    Config::set('statamic.system.multisite', true);

    Site::setSites([
        'one' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/one',
        ],
        'two' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/two',
        ],
    ]);

    Collection::make('comments')->sites(['one', 'two'])->save();

    $this
        ->from('/two/something')
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
    $this->assertSame($entry->locale(), 'two');
});

it('can store entry and ensure created in correct site by current site fallback', function () {
    Config::set('statamic.editions.pro', true);
    Config::set('statamic.system.multisite', true);

    Site::setSites([
        'one' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/one',
        ],
        'two' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/two',
        ],
    ]);

    Site::setCurrent('two');

    Collection::make('comments')->sites(['one', 'two'])->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');
    $this->assertSame($entry->locale(), 'two');
});

it('can store entry and ensure created in correct site when site in request payload does not exist', function ($site) {
    Config::set('statamic.editions.pro', true);
    Config::set('statamic.system.multisite', true);

    Site::setSites([
        'one' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/one',
        ],
        'two' => [
            'name' => config('app.name'),
            'locale' => 'en_US',
            'url' => '/two',
        ],
    ]);

    Collection::make('comments')->sites(['one', 'two'])->save();

    $this
        ->from('/two/something')
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'site' => $site,
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->locale(), 'two');
})->with([
    'unknown handle' => ['three'],
    'array' => [['one']],
]);

it('can store entry and ensure it isnt created in a site the collection isnt in', function () {
    Config::set('statamic.editions.pro', true);
    Config::set('statamic.system.multisite', true);

    Site::setSites([
        'one' => ['name' => 'One', 'locale' => 'en_US', 'url' => '/one'],
        'two' => ['name' => 'Two', 'locale' => 'en_US', 'url' => '/two'],
    ]);

    Collection::make('comments')->sites(['one'])->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'site' => 'two',
        ])
        ->assertRedirect();

    $this->assertSame('one', Entry::all()->last()->locale());
});

it('can store entry and ensure entry is only saved once', function () {
    Event::fake();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    Event::assertDispatchedTimes(EntrySaved::class, 1);
});

it('can store entry with replicator field', function () {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'things',
                            'field' => [
                                'sets' => [
                                    'thing' => [
                                        'display' => 'Thing',
                                        'fields' => [
                                            [
                                                'handle' => 'link',
                                                'field' => [
                                                    'type' => 'text',
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                                'type' => 'replicator',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'things' => [
                [
                    'text' => 'Woop die whoop!',
                ],
                [
                    'text' => 'I have a Blue Peter badge!',
                ],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertIsArray($entry->get('things'));
    $this->assertCount(2, $entry->get('things'));
});

it('can store entry with replicator field and an assets field inside the replicator', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'things',
                            'field' => [
                                'sets' => [
                                    'thing' => [
                                        'display' => 'Thing',
                                        'fields' => [
                                            [
                                                'handle' => 'link',
                                                'field' => [
                                                    'type' => 'text',
                                                ],
                                            ],
                                            [
                                                'handle' => 'document',
                                                'field' => [
                                                    'mode' => 'list',
                                                    'container' => 'assets',
                                                    'restrict' => false,
                                                    'allow_uploads' => true,
                                                    'show_filename' => true,
                                                    'display' => 'Document',
                                                    'type' => 'assets',
                                                    'icon' => 'assets',
                                                    'listable' => 'hidden',
                                                    'max_items' => 1,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                                'type' => 'replicator',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this->withoutExceptionHandling();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'things' => [
                [
                    'link' => 'Woop die whoop!',
                ],
                [
                    'document' => UploadedFile::fake()->create('document.pdf', 100),
                ],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'This is great');
    $this->assertSame($entry->slug(), 'this-is-great');

    $this->assertIsArray($entry->get('things'));
    $this->assertCount(2, $entry->get('things'));

    $this->assertIsString($entry->get('things')[0]['link']);
    $this->assertIsString($entry->get('things')[1]['document']);
});

it('can store entry with replicator field and set types', function ($sets) {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'things',
                            'field' => [
                                'type' => 'replicator',
                                'sets' => $sets,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'things' => [
                [
                    'type' => 'link',
                    'url' => 'https://example.com',
                ],
                [
                    'type' => 'event',
                    'happened_on' => '2009-06-06',
                ],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame([
        ['url' => 'https://example.com', 'type' => 'link'],
        ['happened_on' => '2009', 'type' => 'event'],
    ], $entry->get('things'));
})->with([
    'legacy sets' => [[
        'link' => [
            'fields' => [
                ['handle' => 'url', 'field' => ['type' => 'text']],
            ],
        ],
        'event' => [
            'fields' => [
                ['handle' => 'happened_on', 'field' => ['type' => 'date', 'format' => 'Y']],
            ],
        ],
    ]],
    'grouped sets' => [[
        'main' => [
            'sets' => [
                'link' => [
                    'fields' => [
                        ['handle' => 'url', 'field' => ['type' => 'text']],
                    ],
                ],
            ],
        ],
        'other' => [
            'sets' => [
                'event' => [
                    'fields' => [
                        ['handle' => 'happened_on', 'field' => ['type' => 'date', 'format' => 'Y']],
                    ],
                ],
            ],
        ],
    ]],
]);

it('cant store entry with replicator field and an invalid set type', function ($type) {
    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'things',
                            'field' => [
                                'type' => 'replicator',
                                'sets' => [
                                    'link' => [
                                        'fields' => [
                                            ['handle' => 'url', 'field' => ['type' => 'text']],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'slug' => 'this-is-great',
            'things' => [
                [
                    'type' => $type,
                    'url' => 'https://example.com',
                ],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('things.0.type');

    $this->assertNull(Entry::all()->last());
})->with([
    'unknown handle' => ['nonexistent'],
    'array' => [['link']],
]);

it('can store entry with grid field', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('comments')
        ->setNamespace('collections.comments')
        ->setContents([
            'title' => 'Comments',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'products',
                            'field' => [
                                'fields' => [
                                    [
                                        'handle' => 'product_name',
                                        'field' => [
                                            'type' => 'text',
                                            'display' => 'Product Name',
                                        ],
                                    ],
                                    [
                                        'handle' => 'product_image',
                                        'field' => [
                                            'mode' => 'list',
                                            'container' => 'assets',
                                            'restrict' => false,
                                            'allow_uploads' => true,
                                            'show_filename' => true,
                                            'display' => 'Product Image',
                                            'type' => 'assets',
                                            'icon' => 'assets',
                                            'listable' => 'hidden',
                                            'max_items' => 1,
                                        ],
                                    ],
                                ],
                                'type' => 'grid',
                                'display' => 'Products',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'Product Review',
            'slug' => 'product-review',
            'products' => [
                [
                    'product_name' => 'Widget Pro',
                    'product_image' => UploadedFile::fake()->image('widget.jpg'),
                ],
                [
                    'product_name' => 'Gadget Max',
                    'product_image' => UploadedFile::fake()->image('gadget.png'),
                ],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'comments');
    $this->assertSame($entry->get('title'), 'Product Review');
    $this->assertSame($entry->slug(), 'product-review');

    $this->assertIsArray($entry->get('products'));
    $this->assertCount(2, $entry->get('products'));

    $this->assertSame('Widget Pro', $entry->get('products')[0]['product_name']);
    $this->assertIsString($entry->get('products')[0]['product_image']);
    $this->assertStringContainsString('widget.jpg', $entry->get('products')[0]['product_image']);

    $this->assertSame('Gadget Max', $entry->get('products')[1]['product_name']);
    $this->assertIsString($entry->get('products')[1]['product_image']);
    $this->assertStringContainsString('gadget.png', $entry->get('products')[1]['product_image']);
});

it('can store entry with grid and replicator fields and ensure nested fields that arent visible or use antlers are not saved', function () {
    Blueprint::make('comments')->setNamespace('collections.comments')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'rows', 'field' => ['type' => 'grid', 'fields' => [
            ['handle' => 'name', 'field' => ['type' => 'text']],
            ['handle' => 'approved', 'field' => ['type' => 'toggle', 'visibility' => 'hidden']],
            ['handle' => 'note', 'field' => ['type' => 'textarea', 'antlers' => true]],
        ]]],
        ['handle' => 'blocks', 'field' => ['type' => 'replicator', 'sets' => ['main' => ['sets' => ['text' => ['fields' => [
            ['handle' => 'body', 'field' => ['type' => 'text']],
            ['handle' => 'approved', 'field' => ['type' => 'toggle', 'visibility' => 'read_only']],
            ['handle' => 'note', 'field' => ['type' => 'markdown', 'antlers' => true]],
        ]]]]]]],
    ]])->save();

    Collection::make('comments')->save();

    $this
        ->post(route('statamic.guest-entries.store', 'create_comments'), [
            'title' => 'This is great',
            'rows' => [['name' => 'Duncan', 'approved' => '1', 'note' => '{{ title }}', 'not_in_grid' => 'Sneaky']],
            'blocks' => [['type' => 'text', 'body' => 'Hello', 'approved' => '1', 'note' => '{{ title }}', 'not_in_set' => 'Sneaky']],
        ])
        ->assertRedirect();

    $entry = Entry::all()->last();

    $this->assertSame([['name' => 'Duncan']], $entry->get('rows'));
    $this->assertSame([['body' => 'Hello', 'type' => 'text']], $entry->get('blocks'));
});

it('can update entry', function () {
    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');
});

it('can update entry with a submitted slug', function (string $slug, string $expected) {
    Collection::make('albums')->save();

    Entry::make()->id('allo-mate-idee')->collection('albums')->slug('allo-mate')->data(['title' => 'Allo Mate!'])->save();
    Entry::make()->id('hooligan-idee')->collection('albums')->slug('hooligan')->data(['title' => 'Hooligan'])->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'slug' => $slug,
        ])
        ->assertRedirect();

    $this->assertSame($expected, Entry::find('allo-mate-idee')->slug());
    $this->assertSame('hooligan', Entry::find('hooligan-idee')->slug());
})->with([
    'its own slug' => ['allo-mate', 'allo-mate'],
    'a new slug' => ['allo-mate-deluxe', 'allo-mate-deluxe'],
    'another entrys slug' => ['hooligan', 'hooligan-1'],
]);

it('can update entry if collection has title format', function () {
    Collection::make('albums')->titleFormats(['default' => '{{ artist }} - {{ name }}'])->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Guvna B - Allo Mate!',
            'name' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'name' => 'Allo Mate',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Guvna B - Allo Mate');
});

it('can update entry with custom form request', function () {
    Config::set('guest-entries.forms.update_albums.request', FirstCustomUpdateRequest::class);

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('record_label');
});

it('cant update entry using a form that hasnt been configured', function () {
    Collection::make('hahahahaha')->save();

    Entry::make()
        ->id('hahahahaha-idee')
        ->collection('hahahahaha')
        ->slug('smth')
        ->data([
            'title' => 'Smth',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_hahahahaha', 'hahahahaha-idee']), [
            'title' => 'Something',
        ])
        ->assertNotFound();

    $entry = Entry::find('hahahahaha-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'hahahahaha');
    $this->assertSame($entry->get('title'), 'Smth'); // Has not changed
    $this->assertSame($entry->slug(), 'smth');
});

it('cant update entry if it does not belong to the collection', function () {

    Collection::make('pages')->save();
    Collection::make('albums')->save();

    Entry::make()
        ->id('home')
        ->collection('pages')
        ->slug('home')
        ->data([
            'title' => 'Home',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'home']), [
            'title' => 'Hacked',
        ])
        ->assertNotFound();

    $this->assertSame('Home', Entry::find('home')->get('title'));
});

it('cant update entry that does not exist', function () {

    Collection::make('albums')->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'non-existent']), [
            'title' => 'Something',
        ])
        ->assertNotFound();
});

it('cant update entry when the form doesnt define who can update entries', function () {
    Config::set('guest-entries.forms.update_albums.authorize', null);

    Collection::make('albums')->save();

    Entry::make()->id('allo-mate-idee')->collection('albums')->data(['title' => 'Allo Mate!'])->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'title' => 'Hacked',
        ])
        ->assertNotFound();

    $this->assertSame('Allo Mate!', Entry::find('allo-mate-idee')->get('title'));
});

it('can update entry when the logged in user is the author', function () {
    Config::set('guest-entries.forms.update_albums.authorize', 'author');

    Collection::make('albums')->save();

    $author = User::make()->email('author@example.com')->save();

    Entry::make()->id('allo-mate-idee')->collection('albums')->data(['title' => 'Allo Mate!', 'author' => $author->id()])->save();

    $this
        ->actingAs($author)
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'title' => 'Allo Mate',
        ])
        ->assertRedirect();

    $this->assertSame('Allo Mate', Entry::find('allo-mate-idee')->get('title'));
});

it('cant update entry when the user isnt the author', function (bool $loggedIn) {
    Config::set('guest-entries.forms.update_albums.authorize', 'author');

    Collection::make('albums')->save();

    $author = User::make()->email('author@example.com')->save();

    Entry::make()->id('allo-mate-idee')->collection('albums')->data(['title' => 'Allo Mate!', 'author' => $author->id()])->save();

    if ($loggedIn) {
        $this->actingAs(User::make()->email('someone-else@example.com')->save());
    }

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'title' => 'Hacked',
        ])
        ->assertNotFound();

    $this->assertSame('Allo Mate!', Entry::find('allo-mate-idee')->get('title'));
})->with([
    'guest' => [false],
    'another user' => [true],
]);

it('can update entry and user is redirected', function () {
    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            '_redirect' => '/good-good-night',
            'record_label' => 'Unknown',
        ])
        ->assertRedirect('/good-good-night');

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');
});

it('can update entry and ensure required parameters are notsaved', function () {
    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            '_redirect' => '/something',
            '_error_redirect' => '/something-else',
            'record_label' => 'Unknown',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertNull($entry->get('_collection'));
    $this->assertNull($entry->get('_id'));
    $this->assertNull($entry->get('_redirect'));
    $this->assertNull($entry->get('_error_redirect'));
});

it('can update entry and ensure reserved parameters are not saved', function () {
    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'author' => 'original-author',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'id' => 'hijacked-id',
            'origin' => 'some-other-entry',
            'blueprint' => 'some-other-blueprint',
            'template' => 'some-template',
            'layout' => 'some-layout',
            'redirect' => 'https://evil.example',
            'protect' => 'password',
            'author' => 'some-user',
            'order' => 1,
            'updated_by' => 'some-user',
            'updated_at' => 1234567890,
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertNull(Entry::find('hijacked-id'));
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->get('author'), 'original-author');

    $this->assertNull($entry->get('origin'));
    $this->assertNull($entry->get('blueprint'));
    $this->assertNull($entry->get('template'));
    $this->assertNull($entry->get('layout'));
    $this->assertNull($entry->get('redirect'));
    $this->assertNull($entry->redirectUrl());
    $this->assertNull($entry->get('protect'));
    $this->assertNull($entry->get('order'));
    $this->assertNull($entry->get('updated_by'));
    $this->assertNotSame(1234567890, $entry->get('updated_at'));
});

it('can update entry and ensure reserved parameters are saved when they are fillable fields', function () {
    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'template',
                            'field' => [
                                'type' => 'template',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Config::set('guest-entries.forms.update_albums.fields', ['title', 'template']);

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data(['title' => 'Allo Mate!'])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'template' => 'albums/show',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->get('template'), 'albums/show');
});

it('can update entry and ensure updated at is set', function () {
    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
            'updated_at' => 12345,
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertNotNull($entry->get('updated_at'));
    $this->assertNotSame($entry->get('updated_at'), 12345);
});

it('can update entry and ensure published status is set by the form', function () {
    Config::set('guest-entries.forms.update_albums.published', false);

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->published(true)
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'published' => '1',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');
    $this->assertFalse($entry->published());
});

it('can update entry and ensure events are dispatched', function () {
    Event::fake();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    Event::assertDispatchedTimes(GuestEntryUpdated::class, 1);
});

it('can update entry and date is saved as part of file name if dated collection', function () {
    Collection::make('albums')->dated(true)->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'date' => '2021-09-09',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertStringContainsString('2021-09-09.allo-mate.md', $entry->path());
});

it('cant update entry with an invalid date if dated collection', function ($revisionsEnabled) {
    Config::set('statamic.editions.pro', true);
    Config::set('statamic.revisions.enabled', $revisionsEnabled);

    Collection::make('albums')->dated(true)->revisionsEnabled($revisionsEnabled)->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->date('2021-06-06')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'date' => 'not-a-date',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('date');

    $entry = Entry::find('allo-mate-idee');

    $this->assertSame($revisionsEnabled, $entry->revisionsEnabled());
    $this->assertFalse($entry->hasWorkingCopy());
    $this->assertNull($entry->get('record_label'));
    $this->assertStringContainsString('2021-06-06.allo-mate.md', $entry->path());
})->with([
    'without revisions' => [false],
    'with revisions' => [true],
]);

it('can update entry and ensure date is in same format as defined in blueprint', function () {
    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'date',
                            'field' => [
                                'mode' => 'single',
                                'time_enabled' => false,
                                'time_required' => false,
                                'earliest_date' => '1900-01-01',
                                'format' => 'Y',
                                'full_width' => false,
                                'inline' => false,
                                'columns' => 1,
                                'rows' => 1,
                                'display' => 'Date',
                                'type' => 'date',
                                'icon' => 'date',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->dated(false)->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'date' => '2021-09-09',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->get('date'), '2021');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertStringContainsString('allo-mate.md', $entry->path());
});

it('can update entry with date range field', function () {
    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'tour_dates',
                            'field' => [
                                'mode' => 'range',
                                'time_enabled' => false,
                                'time_required' => false,
                                'earliest_date' => '1900-01-01',
                                'format' => 'Y-m-d',
                                'full_width' => false,
                                'inline' => false,
                                'columns' => 1,
                                'rows' => 1,
                                'display' => 'Tour Dates',
                                'type' => 'date',
                                'icon' => 'date',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->dated(false)->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'tour_dates' => [
                'start' => '2024-09-15',
                'end' => '2024-10-20',
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertIsArray($entry->get('tour_dates'));
    $this->assertSame($entry->get('tour_dates')['start'], '2024-09-15');
    $this->assertSame($entry->get('tour_dates')['end'], '2024-10-20');
});

it('can update entry and ensure file can be uploaded', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'attachment' => UploadedFile::fake()->image('something.jpg'),
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertNotNull($entry->get('attachment'));
    $this->assertIsString($entry->get('attachment'));
});

it('can update entry and ensure uploaded SVG file is sanitized', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'attachment' => UploadedFile::fake()->createWithContent('foobar.svg',
                '<?xml version="1.0" encoding="UTF-8" standalone="no"?><svg xmlns="http://www.w3.org/2000/svg" width="500" height="500"><script type="text/javascript">alert(`Bad stuff could go in here.`);</script></svg>'),
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertNotNull($entry->get('attachment'));
    $this->assertIsString($entry->get('attachment'));

    $file = Storage::disk('local')->get($entry->get('attachment'));

    $this->assertStringNotContainsString('<script', $file);
    $this->assertStringNotContainsString('Bad stuff could go in here.', $file);
    $this->assertStringNotContainsString('</script>', $file);
});

it('cant update entry when uploading a PHP file', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachment',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                                'max_items' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'attachment' => UploadedFile::fake()->image('something.php'),
        ])
        ->assertSessionHasErrors('attachment');

    $entry = Entry::find('allo-mate-idee');

    $this->assertNull($entry->get('attachment'));

    Storage::disk('local')->assertMissing('something.php');
});

it('can update entry and ensure multiple files can be uploaded', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'attachments' => [
                UploadedFile::fake()->create('foobar.png'),
                UploadedFile::fake()->create('barfoo.jpg'),
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertNotNull($entry->get('attachments'));
    $this->assertIsArray($entry->get('attachments'));
    $this->assertSame(count($entry->get('attachments')), 2);
});

it('can update entry with one uploaded file and one existing file', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Storage::disk('local')->put('blah-blah-blah.png', '');
    Asset::make()->container('assets')->path('blah-blah-blah.png')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'mode' => 'list',
                                'container' => 'assets',
                                'restrict' => false,
                                'allow_uploads' => true,
                                'show_filename' => true,
                                'display' => 'Attachment',
                                'type' => 'assets',
                                'icon' => 'assets',
                                'listable' => 'hidden',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'attachments' => [
                UploadedFile::fake()->create('foobar.png'),
                'blah-blah-blah.png',
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertNotNull($entry->get('attachments'));
    $this->assertIsArray($entry->get('attachments'));
    $this->assertSame(count($entry->get('attachments')), 2);

    $this->assertStringContainsString('-foobar.png', $entry->get('attachments')[0]);
    $this->assertStringContainsString('blah-blah-blah.png', $entry->get('attachments')[1]);
});

it('can update entry and keep existing files outside of the fields folder that are already on the entry', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Storage::disk('local')->put('foo/blah-blah-blah.png', '');
    Asset::make()->container('assets')->path('foo/blah-blah-blah.png')->save();
    Storage::disk('local')->put('elsewhere/existing.png', '');
    Asset::make()->container('assets')->path('elsewhere/existing.png')->save();
    Storage::disk('local')->put('private/secret.pdf', '');
    Asset::make()->container('assets')->path('private/secret.pdf')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'attachments',
                            'field' => [
                                'type' => 'assets',
                                'container' => 'assets',
                                'folder' => 'foo',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'attachments' => ['elsewhere/existing.png'],
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'attachments' => [
                UploadedFile::fake()->create('foobar.png'),
                'elsewhere/existing.png',
                'foo/blah-blah-blah.png',
                'private/secret.pdf',
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertCount(3, $entry->get('attachments'));
    $this->assertStringContainsString('foo/', $entry->get('attachments')[0]);
    $this->assertSame('elsewhere/existing.png', $entry->get('attachments')[1]);
    $this->assertSame('foo/blah-blah-blah.png', $entry->get('attachments')[2]);
});

it('cant update entry with existing files inside a grid field', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Storage::disk('local')->put('private/secret.pdf', '');
    Asset::make()->container('assets')->path('private/secret.pdf')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'tracks',
                            'field' => [
                                'type' => 'grid',
                                'fields' => [
                                    [
                                        'handle' => 'track_artwork',
                                        'field' => [
                                            'type' => 'assets',
                                            'container' => 'assets',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data(['title' => 'Allo Mate!'])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'tracks' => [
                ['track_artwork' => [UploadedFile::fake()->create('foobar.png'), 'private/secret.pdf']],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertStringContainsString('-foobar.png', $entry->get('tracks')[0]['track_artwork']);
});

it('can update entry with revisions enabled', function () {
    Config::set('statamic.editions.pro', true);
    Config::set('statamic.revisions.enabled', true);

    Collection::make('albums')->revisionsEnabled(true)->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');
    $workingCopy = $entry->workingCopy();

    $this->assertNotNull($entry);
    $this->assertTrue($entry->revisionsEnabled());
    $this->assertTrue($entry->hasWorkingCopy());
    $this->assertSame($entry->collectionHandle(), 'albums');

    $this->assertSame($workingCopy->message(), 'Guest Entry Updated');
    $this->assertSame($workingCopy->action(), 'working');
    $this->assertSame($workingCopy->attributes(), [
        'title' => 'Allo Mate!',
        'slug' => 'allo-mate',
        'published' => true,
        'data' => [
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
            'record_label' => 'Unknown',
        ],
    ]);
});

it('can update entry and date and ensure date is saved normally if not dated collection', function () {
    Blueprint::make('albums')->setNamespace('collections.albums')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'record_label', 'field' => ['type' => 'text']],
        ['handle' => 'date', 'field' => ['type' => 'text']],
    ]])->save();

    Collection::make('albums')->dated(false)->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'date' => '2021-09-09',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->get('date'), '2021-09-09');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertStringContainsString('allo-mate.md', $entry->path());
});

it('can update entry and ensure entry is only saved once', function () {
    Event::fake();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    Event::assertDispatchedTimes(EntrySaved::class, 2);
});

it('can update entry with replicator field', function () {
    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'things',
                            'field' => [
                                'sets' => [
                                    'thing' => [
                                        'display' => 'Thing',
                                        'fields' => [
                                            [
                                                'handle' => 'link',
                                                'field' => [
                                                    'type' => 'text',
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                                'type' => 'replicator',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
            'things' => [
                [
                    'text' => 'Woop die whoop!',
                ],
                [
                    'text' => 'I have a Blue Peter badge!',
                ],
            ],
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertIsArray($entry->get('things'));
    $this->assertCount(2, $entry->get('things'));
});

it('can update entry with replicator field in the newish way', function () {
    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'tabs' => [
                'main' => [
                    'display' => 'Hauptteil',
                    'sections' => [
                        [
                            'fields' => [
                                [
                                    'handle' => 'title',
                                    'field' => [
                                        'type' => 'text',
                                        'validate' => ['required'],
                                    ],
                                ],
                            ],
                        ],
                        [
                            'fields' => [
                                [
                                    'handle' => 'category',
                                    'field' => [
                                        'type' => 'replicator',
                                        'display' => 'Kategorie / Seite',
                                        'sets' => [
                                            'category' => [
                                                'display' => 'Kategorie / Seite',
                                                'sets' => [
                                                    'category' => [
                                                        'display' => 'Kategorie / Seite',
                                                        'fields' => [
                                                            [
                                                                'handle' => 'name',
                                                                'field' => [
                                                                    'type' => 'text',
                                                                    'display' => 'Name',
                                                                ],
                                                            ],
                                                            [
                                                                'handle' => 'checklist',
                                                                'field' => [
                                                                    'type' => 'grid',
                                                                    'display' => 'Checkliste',
                                                                    'mode' => 'stacked',
                                                                    'fields' => [
                                                                        [
                                                                            'handle' => 'hl',
                                                                            'field' => [
                                                                                'type' => 'text',
                                                                                'display' => 'Überschrift',
                                                                                'localizable' => false,
                                                                                'width' => 75,
                                                                            ],
                                                                        ],
                                                                        [
                                                                            'handle' => 'is_done',
                                                                            'field' => [
                                                                                'type' => 'toggle',
                                                                                'display' => 'Erledigt',
                                                                                'localizable' => false,
                                                                                'width' => 25,
                                                                            ],
                                                                        ],
                                                                        [
                                                                            'handle' => 'description',
                                                                            'field' => [
                                                                                'type' => 'textarea',
                                                                                'display' => 'Beschreibung',
                                                                                'localizable' => false,
                                                                            ],
                                                                        ],
                                                                    ],
                                                                ],
                                                            ],
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'title' => 'Checklist',
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'category' => [
                [
                    'id' => 'mfzefa0t',
                    'name' => 'Home',
                    'checklist' => [
                        [
                            'id' => 'mfzefj0y',
                            'hl' => 'Actionbild',
                            'description' => 'Test',
                            'is_done' => true,
                        ],
                        [
                            'id' => 'mfzg61ls',
                            'hl' => 'asdsfgsdg',
                            'description' => 'dfdfdfg',
                        ],
                    ],
                    'type' => 'category',
                    'enabled' => true,
                ],
                [
                    'id' => 'mfzg64m6',
                    'name' => 'Leistungen',
                    'checklist' => [
                        [
                            'id' => 'mfzg68ik',
                            'hl' => 'dfgdfgfd',
                            'is_done' => true,
                            'description' => 'dfgfdgfdg',
                        ],
                        [
                            'id' => 'mfzg6d0f',
                            'hl' => 'gfhgfhgfh',
                            'description' => 'asddfggfdg',
                        ],
                    ],
                    'type' => 'category',
                    'enabled' => true,
                ],
            ],
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'category' => [
                [
                    'id' => 'mfzefa0t',
                    'name' => 'Home',
                    'checklist' => [
                        ['id' => 'mfzefj0y', 'hl' => 'Actionbild', 'description' => 'Test', 'is_done' => true],
                        ['id' => 'mfzg61ls', 'hl' => 'asdsfgsdg', 'description' => 'dfdfdfg'],
                    ],
                    //                    'type' => 'category',
                    'enabled' => true,
                ],
                [
                    'id' => 'mfzg64m6',
                    'name' => 'Leistungen',
                    'checklist' => [
                        ['id' => 'mfzg68ik', 'hl' => 'dfgdfgfd', 'description' => 'dfgfdgfdg'],
                        ['id' => 'mfzg6d0f', 'hl' => 'gfhgfhgfh', 'description' => 'asddfggfdg'],
                    ],
                    //                    'type' => 'category',
                    'enabled' => true,
                ],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');

    $this->assertCount(2, $entry->get('category'));

    $this->assertEquals([
        [
            'id' => 'mfzefa0t',
            'name' => 'Home',
            'checklist' => [
                [
                    'id' => 'mfzefj0y',
                    'hl' => 'Actionbild',
                    'description' => 'Test',
                    'is_done' => true,
                ],
                [
                    'id' => 'mfzg61ls',
                    'hl' => 'asdsfgsdg',
                    'description' => 'dfdfdfg',
                ],
            ],
            'type' => 'category',
            'enabled' => true,
        ],
        [
            'id' => 'mfzg64m6',
            'name' => 'Leistungen',
            'checklist' => [
                [
                    // This one used to have "is_done" set to true, but we unset it in the request.
                    'id' => 'mfzg68ik',
                    'hl' => 'dfgdfgfd',
                    'description' => 'dfgfdgfdg',
                ],
                [
                    'id' => 'mfzg6d0f',
                    'hl' => 'gfhgfhgfh',
                    'description' => 'asddfggfdg',
                ],
            ],
            'type' => 'category',
            'enabled' => true,
        ],
    ], $entry->get('category'));
});

it('can update entry with replicator field and an assets field inside the replicator', function () {
    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'record_label',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'things',
                            'field' => [
                                'sets' => [
                                    'thing' => [
                                        'display' => 'Thing',
                                        'fields' => [
                                            [
                                                'handle' => 'link',
                                                'field' => [
                                                    'type' => 'text',
                                                ],
                                            ],
                                            [
                                                'handle' => 'document',
                                                'field' => [
                                                    'mode' => 'list',
                                                    'container' => 'assets',
                                                    'restrict' => false,
                                                    'allow_uploads' => true,
                                                    'show_filename' => true,
                                                    'display' => 'Document',
                                                    'type' => 'assets',
                                                    'icon' => 'assets',
                                                    'listable' => 'hidden',
                                                    'max_items' => 1,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                                'type' => 'replicator',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'allo-mate-idee']), [
            'record_label' => 'Unknown',
            'things' => [
                [
                    'link' => 'Woop die whoop!',
                ],
                [
                    'document' => UploadedFile::fake()->create('document.pdf', 100),
                ],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Allo Mate!');
    $this->assertSame($entry->get('record_label'), 'Unknown');
    $this->assertSame($entry->slug(), 'allo-mate');

    $this->assertIsArray($entry->get('things'));
    $this->assertCount(2, $entry->get('things'));

    $this->assertIsString($entry->get('things')[0]['link']);
    $this->assertIsString($entry->get('things')[1]['document']);
});

it('can update entry with grid field', function () {
    AssetContainer::make('assets')->disk('local')->save();

    Blueprint::make('albums')
        ->setNamespace('collections.albums')
        ->setContents([
            'title' => 'Albums',
            'sections' => [
                'main' => [
                    'display' => 'main',
                    'fields' => [
                        [
                            'handle' => 'title',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'artist',
                            'field' => [
                                'type' => 'text',
                            ],
                        ],
                        [
                            'handle' => 'slug',
                            'field' => [
                                'type' => 'slug',
                            ],
                        ],
                        [
                            'handle' => 'tracks',
                            'field' => [
                                'fields' => [
                                    [
                                        'handle' => 'track_name',
                                        'field' => [
                                            'type' => 'text',
                                            'display' => 'Track Name',
                                        ],
                                    ],
                                    [
                                        'handle' => 'track_artwork',
                                        'field' => [
                                            'mode' => 'list',
                                            'container' => 'assets',
                                            'restrict' => false,
                                            'allow_uploads' => true,
                                            'show_filename' => true,
                                            'display' => 'Track Artwork',
                                            'type' => 'assets',
                                            'icon' => 'assets',
                                            'listable' => 'hidden',
                                            'max_items' => 1,
                                        ],
                                    ],
                                ],
                                'type' => 'grid',
                                'display' => 'Tracks',
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->save();

    Collection::make('albums')->save();

    Entry::make()
        ->id('album-id-123')
        ->collection('albums')
        ->slug('my-album')
        ->data([
            'title' => 'Greatest Hits',
            'artist' => 'The Artist',
        ])
        ->save();

    $this
        ->patch(route('statamic.guest-entries.update', ['update_albums', 'album-id-123']), [
            'tracks' => [
                [
                    'track_name' => 'First Song',
                    'track_artwork' => UploadedFile::fake()->image('first.jpg'),
                ],
                [
                    'track_name' => 'Second Song',
                    'track_artwork' => UploadedFile::fake()->image('second.png'),
                ],
            ],
        ])
        ->assertRedirect();

    $entry = Entry::find('album-id-123');

    $this->assertNotNull($entry);
    $this->assertSame($entry->collectionHandle(), 'albums');
    $this->assertSame($entry->get('title'), 'Greatest Hits');
    $this->assertSame($entry->get('artist'), 'The Artist');
    $this->assertSame($entry->slug(), 'my-album');

    $this->assertIsArray($entry->get('tracks'));
    $this->assertCount(2, $entry->get('tracks'));

    $this->assertSame('First Song', $entry->get('tracks')[0]['track_name']);
    $this->assertIsString($entry->get('tracks')[0]['track_artwork']);
    $this->assertStringContainsString('first.jpg', $entry->get('tracks')[0]['track_artwork']);

    $this->assertSame('Second Song', $entry->get('tracks')[1]['track_name']);
    $this->assertIsString($entry->get('tracks')[1]['track_artwork']);
    $this->assertStringContainsString('second.png', $entry->get('tracks')[1]['track_artwork']);
});

it('can destroy entry', function () {
    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'allo-mate-idee']))
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNull($entry);
});

it('cant destroy entry using a form that hasnt been configured', function () {
    Collection::make('blahblah')->save();

    Entry::make()
        ->id('arg')
        ->collection('blahblah')
        ->slug('arg')
        ->data([
            'title' => 'Arrrrgg!',
        ])
        ->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_blahblah', 'arg']))
        ->assertNotFound();

    $entry = Entry::find('arg');

    $this->assertNotNull($entry);
});

it('cant destroy entry if it does not belong to the collection', function () {

    Collection::make('pages')->save();
    Collection::make('albums')->save();

    Entry::make()
        ->id('home')
        ->collection('pages')
        ->slug('home')
        ->data([
            'title' => 'Home',
        ])
        ->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'home']))
        ->assertNotFound();

    $this->assertNotNull(Entry::find('home'));
});

it('cant destroy entry that does not exist', function () {

    Collection::make('albums')->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'non-existent']))
        ->assertNotFound();
});

it('cant destroy entry when the form doesnt define who can delete entries', function () {
    Config::set('guest-entries.forms.delete_albums.authorize', null);

    Collection::make('albums')->save();

    Entry::make()->id('allo-mate-idee')->collection('albums')->data(['title' => 'Allo Mate!'])->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'allo-mate-idee']))
        ->assertNotFound();

    $this->assertNotNull(Entry::find('allo-mate-idee'));
});

it('cant destroy entry when the user isnt the author', function () {
    Config::set('guest-entries.forms.delete_albums.authorize', 'author');

    Collection::make('albums')->save();

    $author = User::make()->email('author@example.com')->save();

    Entry::make()->id('allo-mate-idee')->collection('albums')->data(['title' => 'Allo Mate!', 'author' => $author->id()])->save();

    $this
        ->actingAs(User::make()->email('someone-else@example.com')->save())
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'allo-mate-idee']))
        ->assertNotFound();

    $this->assertNotNull(Entry::find('allo-mate-idee'));
});

it('can destroy entry and user is redirected', function () {
    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'allo-mate-idee']), [
            '_redirect' => '/allo-mate',
        ])
        ->assertRedirect('/allo-mate');

    $entry = Entry::find('allo-mate-idee');

    $this->assertNull($entry);
});

it('can destroy entry and ensure events are dispatched', function () {
    Event::fake();

    Collection::make('albums')->save();

    Entry::make()
        ->id('allo-mate-idee')
        ->collection('albums')
        ->slug('allo-mate')
        ->data([
            'title' => 'Allo Mate!',
            'artist' => 'Guvna B',
        ])
        ->save();

    $this
        ->delete(route('statamic.guest-entries.destroy', ['delete_albums', 'allo-mate-idee']))
        ->assertRedirect();

    $entry = Entry::find('allo-mate-idee');

    $this->assertNull($entry);

    Event::assertDispatchedTimes(GuestEntryDeleted::class, 1);
});
