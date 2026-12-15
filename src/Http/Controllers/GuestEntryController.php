<?php

namespace DuncanMcClean\GuestEntries\Http\Controllers;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use DuncanMcClean\GuestEntries\Events\GuestEntryCreated;
use DuncanMcClean\GuestEntries\Events\GuestEntryDeleted;
use DuncanMcClean\GuestEntries\Events\GuestEntryUpdated;
use DuncanMcClean\GuestEntries\Exceptions\AssetContainerNotSpecified;
use DuncanMcClean\GuestEntries\Http\Requests\DestroyRequest;
use DuncanMcClean\GuestEntries\Http\Requests\StoreRequest;
use DuncanMcClean\GuestEntries\Http\Requests\UpdateRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Statamic\Contracts\Assets\AssetContainer as AssetContainerContract;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Entry;
use Statamic\Facades\Site as SiteFacade;
use Statamic\Facades\Stache;
use Statamic\Facades\User;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Assets\Assets as AssetFieldtype;
use Statamic\Fieldtypes\Date as DateFieldtype;
use Statamic\Fieldtypes\Grid;
use Statamic\Fieldtypes\Replicator;
use Statamic\Revisions\Revision;
use Statamic\Rules\AllowedFile;
use Statamic\Sites\Site;
use Statamic\Support\Str as StatamicStr;
use Statamic\Support\Svg;
use TypeError;

class GuestEntryController extends Controller
{
    public function store(StoreRequest $request)
    {
        if (! $this->honeypotPassed($request)) {
            return $this->withSuccess($request);
        }

        $form = $request->form();
        $blueprint = $form->blueprint();
        $collection = $form->collection();

        /** @var \Statamic\Entries\Entry $entry */
        $entry = Entry::make()
            ->collection($collection->handle())
            ->blueprint($blueprint->handle())
            ->locale($site = $this->guessSiteFromRequest($request, $collection))
            ->published($form->published() ?? false);

        // By setting the ID here, it can be used as a dynamic folder name in the Assets fieldtype.
        // However, this will only work for the Stache driver.
        if (config('statamic.eloquent-driver.entries.driver', 'file') === 'file') {
            $entry->id(Stache::generateId());
        }

        $values = $request->only($form->fillableFields($blueprint));
        $slug = Arr::pull($values, 'slug');

        if ($collection->dated()) {
            $this->setEntryDate($entry, Arr::pull($values, 'date') ?? now());
        }

        if ($blueprint->hasField('author') && $user = User::current()) {
            $entry->set('author', $user->id());
        }

        foreach ($values as $key => $value) {
            $field = $blueprint->field($key);

            $entry->set(
                $key,
                $field
                    ? $this->processField($entry, $field, $key, $value, $request)
                    : $value
            );
        }

        if (is_string($slug)) {
            $entry->slug($this->uniqueSlug($entry, $slug));
        } elseif ($blueprint->hasField('title')) {
            $entry->slug($this->generateEntrySlug($entry));
        }

        if ($collection->hasStructure() && $structure = $collection->structure()) {
            $tree = $structure->in($site->handle());

            $entry->afterSave(function ($entry) use ($tree) {
                $tree->append($entry)->save();

                Stache::store('entries')
                    ->store($entry->collectionHandle())
                    ->updateUris([$entry->id()]);
            });
        }

        $entry->touch();

        event(new GuestEntryCreated($entry));

        return $this->withSuccess($request);
    }

    private function setEntryDate($entry, mixed $date): void
    {
        try {
            $entry->date($date);
        } catch (InvalidFormatException|TypeError) {
            throw ValidationException::withMessages([
                'date' => __('validation.date', ['attribute' => 'date']),
            ]);
        }
    }

    public function update(UpdateRequest $request)
    {
        if (! $this->honeypotPassed($request)) {
            return $this->withSuccess($request);
        }

        $form = $request->form();

        /** @var \Statamic\Entries\Entry $entry */
        $entry = $request->entry();

        /** @var array $data */
        $data = $entry->data()->toArray();

        $values = $request->only($form->fillableFields($entry->blueprint()));
        $slug = Arr::pull($values, 'slug');
        $date = $entry->collection()->dated() ? Arr::pull($values, 'date') : null;

        if (is_string($slug)) {
            $entry->slug($this->uniqueSlug($entry, $slug));
        }

        if (! is_null($form->published())) {
            $entry->published($form->published());
        }

        foreach ($values as $key => $value) {
            $field = $entry->blueprint()->field($key);

            $data[$key] = $field
                ? $this->processField($entry, $field, $key, $value, $request)
                : $value;
        }

        if ($entry->revisionsEnabled()) {
            /** @var Revision $revision */
            $revision = $entry->makeWorkingCopy();

            $revision->attributes([
                'title' => $entry->get('title'),
                'slug' => $entry->slug(),
                'published' => $entry->published(),
                'data' => $data,
            ]);

            if ($date) {
                $revision->date($this->parseDate('date', $date));
            }

            if ($request->user()) {
                $revision->user($revision->user());
            }

            $revision->message(__('Guest Entry Updated'));

            $revision->save();
            $entry->save();
        } else {
            if ($date) {
                $this->setEntryDate($entry, $date);
            }

            $entry->data($data);
            $entry->touch();
        }

        event(new GuestEntryUpdated($entry));

        return $this->withSuccess($request);
    }

    public function destroy(DestroyRequest $request)
    {
        if (! $this->honeypotPassed($request)) {
            return $this->withSuccess($request);
        }

        $entry = $request->entry();

        $entry->delete();

        event(new GuestEntryDeleted($entry));

        return $this->withSuccess($request);
    }

    protected function processField($entry, Field $field, $key, $value, $request): mixed
    {
        if ($field && $field->fieldtype() instanceof Replicator) {
            $replicatorField = $field;
            $sets = $replicatorField->fieldtype()->flattenedSetsConfig();

            return collect($value)
                ->map(function ($item, $index) use ($entry, $replicatorField, $sets, $request) {
                    $set = $item['type'] ?? $sets->keys()->first();

                    if (! is_string($set) || ! $sets->has($set)) {
                        $key = "{$replicatorField->handle()}.{$index}.type";

                        throw ValidationException::withMessages([
                            $key => __('validation.in', ['attribute' => $key]),
                        ]);
                    }

                    $setFields = $replicatorField->fieldtype()->fields($set, $index);

                    return collect($item)
                        ->reject(function ($value, $fieldHandle) {
                            return $fieldHandle === 'type';
                        })
                        ->filter(function ($value, $fieldHandle) use ($setFields) {
                            $field = $setFields->get($fieldHandle);

                            return in_array($fieldHandle, ['id', 'enabled'])
                                || ($field?->visibility() === 'visible' && ! $field->get('antlers'));
                        })
                        ->map(function ($value, $fieldHandle) use ($entry, $replicatorField, $index, $setFields, $request) {
                            $field = $setFields->get($fieldHandle);

                            $key = "{$replicatorField->handle()}.{$index}.{$fieldHandle}";

                            return $field
                                ? $this->processField($entry, $field, $key, $value, $request)
                                : $value;
                        })
                        ->merge(['type' => $set])
                        ->toArray();
                })
                ->toArray();
        }

        if ($field && $field->fieldtype() instanceof Grid) {
            $gridField = $field;

            return collect($value)
                ->map(function ($rowValue, $index) use ($entry, $gridField, $request) {
                    return collect($rowValue)
                        ->filter(function ($value, $fieldHandle) use ($gridField) {
                            $field = $gridField->fieldtype()->fields()->get($fieldHandle);

                            return $fieldHandle === 'id'
                                || ($field?->visibility() === 'visible' && ! $field->get('antlers'));
                        })
                        ->map(function ($value, $fieldHandle) use ($entry, $gridField, $request, $index) {
                            $field = $gridField->fieldtype()->fields()->get($fieldHandle);

                            $key = "{$gridField->handle()}.{$index}.{$fieldHandle}";

                            return $field
                                ? $this->processField($entry, $field, $key, $value, $request)
                                : $value;
                        })
                        ->toArray();
                })
                ->toArray();
        }

        if ($field && $field->fieldtype() instanceof AssetFieldtype) {
            $value = $this->uploadFile($entry, $key, $field, $request);
        }

        if ($value && $field && $field->fieldtype() instanceof DateFieldtype) {
            if (is_array($value) && isset($value['start']) && isset($value['end'])) {
                $start = $this->parseDate("{$key}.start", $value['start']);
                $end = $this->parseDate("{$key}.end", $value['end']);

                $format = $field->fieldtype()->config(
                    'format',
                    strlen($value['start']) > 10 ? $field->fieldtype()::DEFAULT_DATETIME_FORMAT : $field->fieldtype()::DEFAULT_DATE_FORMAT
                );

                $value = [
                    'start' => $start->format($format),
                    'end' => $end->format($format),
                ];
            } else {
                // Handle single mode (value is a string)
                $date = $this->parseDate($key, $value);

                $format = $field->fieldtype()->config(
                    'format',
                    strlen($value) > 10 ? $field->fieldtype()::DEFAULT_DATETIME_FORMAT : $field->fieldtype()::DEFAULT_DATE_FORMAT
                );

                $value = $date->format($format);
            }
        }

        return $value;
    }

    private function parseDate(string $key, mixed $value): Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException|TypeError) {
            throw ValidationException::withMessages([
                $key => __('validation.date', ['attribute' => $key]),
            ]);
        }
    }

    protected function generateEntrySlug($entry): string
    {
        $title = $entry->get('title') ?? $entry->autoGeneratedTitle();

        if (is_array($title)) {
            throw ValidationException::withMessages([
                'title' => __('validation.string', ['attribute' => 'title']),
            ]);
        }

        return $this->uniqueSlug($entry, Str::slug($title, '-', $entry->site()->lang()));
    }

    private function uniqueSlug(EntryContract $entry, string $slug): string
    {
        $iteration = 0;

        // Entries slugify their slugs when they're retrieved, so we need to compare against the slugified version.
        $slug = $originalSlug = StatamicStr::slug($slug, '-', $entry->site()->lang());

        while (true) {
            $query = Entry::query()
                ->where('collection', $entry->collectionHandle())
                ->where('site', $entry->site()->handle())
                ->where('slug', $slug)
                ->when($entry->id(), fn ($query, $id) => $query->where('id', '!=', $id));

            if ($structure = $entry->collection()->structure()) {
                $query->where('parent', $entry->parent()?->id() ?? $structure->in($entry->locale())?->root()['entry'] ?? null);
            }

            $exists = $query->count() > 0;

            if (! $exists) {
                return $slug;
            }

            $iteration++;
            $slug = $originalSlug.'-'.$iteration;
        }
    }

    protected function uploadFile($entry, string $key, Field $field, Request $request)
    {
        if (! isset($field->config()['container'])) {
            throw new AssetContainerNotSpecified("Please specify an asset container on your [{$key}] field, in order for file uploads to work.");
        }

        /** @var \Statamic\Assets\AssetContainer $assetContainer */
        $assetContainer = AssetContainer::findByHandle($field->config()['container']);

        $files = [];
        $folder = $this->uploadFolder($entry, $field, $request);

        // Handle uploaded files.
        $uploadedFiles = $request->file($key);

        if (! is_array($uploadedFiles)) {
            $uploadedFiles = [$uploadedFiles];
        }

        $uploadedFiles = collect($uploadedFiles)
            ->each(function ($file) use ($key) {
                $validator = Validator::make([$key => $file], [
                    $key => ['file', new AllowedFile],
                ]);

                if ($validator->fails()) {
                    throw ValidationException::withMessages($validator->errors()->toArray());
                }
            })
            ->filter()
            ->toArray();

        /* @var \Illuminate\Http\Testing\File $file */
        foreach ($uploadedFiles as $uploadedFile) {
            if ($this->isSvg($uploadedFile)) {
                File::put($uploadedFile->getPathname(), Svg::sanitize(File::get($uploadedFile->getPathname())));
            }

            $path = '/'.$uploadedFile->storeAs(
                path: $folder ?? '',
                name: now()->timestamp.'-'.$uploadedFile->getClientOriginalName(),
                options: ['disk' => $assetContainer->diskHandle()]
            );

            // Does path start with a '/'? If so, strip it off.
            if (substr($path, 0, 1) === '/') {
                $path = substr($path, 1);
            }

            // Ensure asset is created in Statamic (otherwise, it won't show up in
            // the Control Panel for sites with the Stache watcher disabled).
            $asset = Asset::make()
                ->container($assetContainer->handle())
                ->path($path);

            $asset->save();

            // Push to the array
            $files[] = $path;
        }

        $existingFilesFolder = is_null($field->get('folder')) && $field->get('dynamic') === 'slug'
            ? null
            : $folder;

        foreach ($this->existingFiles($entry, $key, $existingFilesFolder, $assetContainer, $request) as $existingFile) {
            $files[] = $existingFile;
        }

        if (count($files) === 0) {
            return null;
        }

        if (count($files) === 1) {
            return $files[0];
        }

        return $files;
    }

    private function isSvg(UploadedFile $file): bool
    {
        return Str::lower(trim($file->getClientOriginalExtension())) === 'svg'
            || $file->getMimeType() === 'image/svg+xml';
    }

    private function uploadFolder(EntryContract $entry, Field $field, Request $request): ?string
    {
        return match (true) {
            ! is_null($field->get('folder')) => $field->get('folder'),
            $field->get('dynamic') === 'id' => $entry->id(),
            $field->get('dynamic') === 'slug' => Str::slug($entry->slug() ?? $request->get('slug') ?? $request->get('title'), '-', $entry->site()->lang()) ?: null,
            $field->get('dynamic') === 'author' => $this->authorFolder($entry),
            default => '',
        };
    }

    private function authorFolder(EntryContract $entry): ?string
    {
        return User::find($entry->authors()->first())?->id();
    }

    private function existingFiles(EntryContract $entry, string $key, ?string $folder, AssetContainerContract $assetContainer, Request $request): array
    {
        $filesOnEntry = Arr::flatten(Arr::wrap($entry->value(Str::before($key, '.'))));

        return collect(Arr::wrap($request->get($key)))
            ->filter(fn ($path) => is_string($path) && $assetContainer->asset($path))
            ->filter(fn (string $path) => in_array($path, $filesOnEntry) || $this->isWithinFolder($path, $folder))
            ->values()
            ->all();
    }

    private function isWithinFolder(string $path, ?string $folder): bool
    {
        if (is_null($folder)) {
            return false;
        }

        $folder = trim($folder, '/');

        if ($folder === '') {
            return true;
        }

        return Str::startsWith($path, "{$folder}/");
    }

    protected function honeypotPassed(Request $request): ?bool
    {
        $honeypot = config('guest-entries.honeypot');

        if (! $honeypot) {
            return true;
        }

        return empty($request->get($honeypot));
    }

    protected function guessSiteFromRequest(Request $request, CollectionContract $collection): Site
    {
        $sites = SiteFacade::all()->only($collection->sites()->all());

        $site = $request->get('site');

        if (is_string($site) && $sites->has($site)) {
            return $sites->get($site);
        }

        foreach ($sites as $site) {
            if (Str::contains($request->url(), $site->url())) {
                return $site;
            }
        }

        if ($referer = $request->header('referer')) {
            foreach ($sites as $site) {
                if (Str::contains($referer, $site->url())) {
                    return $site;
                }
            }
        }

        return $sites->get(SiteFacade::current()->handle()) ?? $sites->first();
    }

    protected function withSuccess(FormRequest $request, array $data = [])
    {
        if ($request->wantsJson()) {
            $data = array_merge($data, [
                'status' => 'success',
                'message' => null,
            ]);

            return response()->json($data);
        }

        $request->session()->flash('guest-entries.success', true);

        return $request->redirectUrl()
            ? redirect($request->redirectUrl())->with($data)
            : back()->with($data);
    }
}
