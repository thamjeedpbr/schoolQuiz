<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Medium;
use App\Enums\QuestionGroupType;
use App\Models\QuestionGroup;
use App\Models\Subject;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Creating and editing a question group, with its icon and photos.
 *
 * One home for the rules so the panel form and the AI connector cannot drift:
 * QuestionGroupController and the MCP group tools both validate with rules()
 * and save through create()/update(). Files are validated by the same rules -
 * a photo fetched for an assistant passes exactly the checks an upload does.
 */
final class SaveQuestionGroup
{
    /**
     * Validation rules. `$request` carries the input (and files) being checked,
     * `$record` the group being edited, for the photo cap - less the `$removing`
     * photos that go in the same save.
     *
     * @return array<string, mixed>
     */
    public static function rules(Request $request, ?QuestionGroup $record = null, int $removing = 0): array
    {
        return [
            'type' => ['required', Rule::enum(QuestionGroupType::class)],
            // One medium per group, like a question. The name and the passage are
            // written in it, and only children reading that medium are shown it.
            'medium' => ['required', Rule::enum(Medium::class)],

            'name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],

            // Required by the type that needs it, ignored by the ones that do not
            // - a quiz group with a stray passage would render an empty reader.
            'reference_text' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === QuestionGroupType::ReadAndAnswer->value),
                'nullable', 'string', 'max:20000',
            ],
            'video_url' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === QuestionGroupType::WatchAndAnswer->value),
                'nullable', 'string', 'max:500', 'url',
            ],

            'grade_id' => ['nullable', 'integer', Rule::exists('grades', 'id')],
            // The set's subject is one of its own exam category's - the category
            // sent, else the one it already has, else the default.
            'subject_id' => ['nullable', 'integer', Rule::exists('subjects', 'id')->where(
                fn ($q) => $q->whereIn('id', Subject::query()->inExamCategory(
                    $request->filled('exam_category_id') ? $request->integer('exam_category_id') : $record?->exam_category_id,
                )->select('id')),
            )],
            'exam_category_id' => ['nullable', 'integer', Rule::exists('exam_categories', 'id')],

            'order' => ['required', 'integer', 'min:0', 'max:999'],
            'is_active' => ['boolean'],
            'is_featured' => ['boolean'],

            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],

            // PNG and WebP only: the app draws this against its own background,
            // so the artwork needs an alpha channel. A JPEG arrives in a white box.
            'icon' => ['nullable', 'image', 'mimes:png,webp', 'max:1024'],

            // Read-and-answer only; refused rather than silently dropped on any
            // other type, so nobody uploads ten pictures that never appear.
            'photos' => [
                'nullable', 'array',
                Rule::prohibitedIf(fn (): bool => $request->input('type') !== QuestionGroupType::ReadAndAnswer->value),
                function (string $attribute, mixed $value, Closure $fail) use ($record, $removing): void {
                    $existing = $record instanceof QuestionGroup ? $record->getMedia(QuestionGroup::PHOTOS)->count() - $removing : 0;

                    if (is_array($value) && $existing + count($value) > QuestionGroup::MAX_PHOTOS) {
                        $fail('A set can carry at most '.QuestionGroup::MAX_PHOTOS.' photos.');
                    }
                },
            ],
            'photos.*' => ['image', 'mimes:jpeg,jpg,png,webp', 'max:4096'],
        ];
    }

    /**
     * The columns to write from validated input.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function attributes(array $validated): array
    {
        // `icon` and `photos` are files, not columns.
        unset($validated['icon'], $validated['photos']);

        // Clear the content field the chosen type does not use, so switching a
        // group from "read and answer" to "quiz" does not leave a passage behind
        // that nothing renders and nobody can see to delete.
        $type = QuestionGroupType::from((string) $validated['type']);

        if (! $type->needsReferenceText()) {
            $validated['reference_text'] = null;
        }

        if (! $type->needsVideo()) {
            $validated['video_url'] = null;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<UploadedFile>  $photos
     */
    public function create(array $validated, ?int $creatorId, ?UploadedFile $icon = null, array $photos = []): QuestionGroup
    {
        return DB::transaction(function () use ($validated, $creatorId, $icon, $photos): QuestionGroup {
            $group = QuestionGroup::query()->create([...self::attributes($validated), 'created_by' => $creatorId]);
            $this->storeFiles($group, $icon, $photos);

            return $group;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<UploadedFile>  $photos
     */
    public function update(QuestionGroup $group, array $validated, ?UploadedFile $icon = null, array $photos = []): QuestionGroup
    {
        $group->update(self::attributes($validated));
        $this->storeFiles($group, $icon, $photos);

        return $group;
    }

    /**
     * Replaces the icon and appends photos to the carousel. Photos left on a
     * set that has since changed type are kept but not served
     * (QuestionGroup::photos()), so switching back does not lose them.
     *
     * @param  list<UploadedFile>  $photos
     */
    public function storeFiles(QuestionGroup $group, ?UploadedFile $icon, array $photos): void
    {
        if ($icon !== null) {
            $group->addMedia($icon)->toMediaCollection(QuestionGroup::ICON);
        }

        foreach ($photos as $photo) {
            $group->addMedia($photo)->toMediaCollection(QuestionGroup::PHOTOS);
        }
    }
}
