<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Badge;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Badges. The criteria are three form fields rather than raw JSON, so a
 * non-technical admin can add an achievement without hand-writing a payload.
 */
final class BadgeController extends AdminController
{
    use CrudController;

    /** What an admin can pick from, matching what EvaluateBadges understands. */
    public const CRITERIA_TYPES = [
        'total_correct' => 'Total correct answers',
        'total_answered' => 'Total questions answered',
        'total_points' => 'Total points scored',
        'daily_streak' => 'Days practised in a row',
        'correct_streak' => 'Correct answers in a row (one subject)',
        'level' => 'Level reached',
        'subject_mastery' => 'Mastery % in one subject',
    ];

    protected function model(): string
    {
        return Badge::class;
    }

    protected function routeName(): string
    {
        return 'admin.badges';
    }

    protected function viewPath(): string
    {
        return 'badges';
    }

    protected function label(): string
    {
        return 'Badge';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'code' => ['required', 'string', 'max:50', Rule::unique('badges', 'code')->ignore($record)],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'array'],
            'description.ml' => ['nullable', 'string', 'max:255'],
            'description.en' => ['nullable', 'string', 'max:255'],
            'criteria_type' => ['required', Rule::in(array_keys(self::CRITERIA_TYPES))],
            'criteria_value' => ['required', 'integer', 'min:1'],
            'criteria_subject_code' => ['nullable', 'string', 'exists:subjects,code'],
            'criteria_after_level' => ['nullable', 'integer', 'min:1'],
            'icon' => ['nullable', 'string', 'max:16'],
            'order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
            'icon_image' => Badge::ICON_RULES,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        // A file, not a column.
        unset($validated['icon_image']);

        $criteria = [
            'type' => $validated['criteria_type'],
            'value' => (int) $validated['criteria_value'],
        ];

        if ($validated['criteria_type'] === 'subject_mastery' && ! empty($validated['criteria_subject_code'])) {
            $criteria['subject_code'] = $validated['criteria_subject_code'];
        }

        if (! empty($validated['criteria_after_level'])) {
            $criteria['after_level'] = (int) $validated['criteria_after_level'];
        }

        unset(
            $validated['criteria_type'],
            $validated['criteria_value'],
            $validated['criteria_subject_code'],
            $validated['criteria_after_level'],
        );

        return [...$validated, 'criteria' => $criteria];
    }

    /** One picture each: a new upload replaces the old one. */
    protected function afterSave(Model $record, Request $request): void
    {
        $image = $request->file('icon_image');

        if ($record instanceof Badge && $image instanceof UploadedFile) {
            $record->addMedia($image)->toMediaCollection(Badge::ICON);
        }
    }

    /** Removes the picture and leaves the rest of the badge alone. */
    public function deleteIcon(Badge $badge): RedirectResponse
    {
        $badge->clearMediaCollection(Badge::ICON);

        return back()->with('status', 'Image removed.');
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['media'];
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'criteriaTypes' => self::CRITERIA_TYPES,
            'subjectCodes' => Subject::query()->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->code => $s->translate('name')])->all(),
        ];
    }

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var Badge $record */
        return match (true) {
            $record->students()->exists() => 'Students have earned this badge, and deleting it would take it from them. Untick Active instead.',
            default => null,
        };
    }
}
