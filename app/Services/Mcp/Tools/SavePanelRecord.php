<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Concerns\HasExamCategory;
use App\Models\ExamCategory;
use App\Services\Mcp\ContentPresenter;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\PanelForm;
use App\Services\Mcp\ToolError;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

/**
 * One of the panel's simple forms as a tool: without `id` it adds a record, with
 * `id` it changes only the fields sent. Validation and saving are the panel's
 * own (PanelForm); a subclass only describes the form.
 */
abstract class SavePanelRecord extends Tool
{
    public function __construct(private readonly PanelForm $form) {}

    /** @return class-string<Model> */
    abstract protected function model(): string;

    /** What to call one of them in messages. */
    abstract protected function label(): string;

    /**
     * Fields in two languages, sent as `{field}_ml` and `{field}_en`, with the
     * longest text the form takes.
     *
     * @return array<string, int>
     */
    abstract protected function words(): array;

    /** @return array<string, array<string, mixed>> the other fields, as JSON Schema */
    abstract protected function fields(): array;

    /** @return array<string, mixed> what a new record starts from */
    protected function defaults(): array
    {
        return [];
    }

    /**
     * The form's picture, if it has one: the field the form calls it, the
     * argument it is sent as, and the media collection it lands in.
     *
     * @return array{field: string, argument: string, collection: string}|null
     */
    protected function picture(): ?array
    {
        return null;
    }

    /**
     * Last change to the form's input before it is validated.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function prepare(array $input): array
    {
        return $input;
    }

    public function writes(): bool
    {
        return true;
    }

    public function fileParams(): array
    {
        $picture = $this->picture();

        return $picture === null ? [] : [$picture['argument']];
    }

    public function inputSchema(): array
    {
        $properties = ['id' => ['type' => 'integer', 'description' => "The {$this->label()} to change. Leave out to add a new one."]];

        if ($this->perCategory()) {
            $properties['exam_category_id'] = ['type' => 'integer', 'description' => 'For a new one: the exam category it belongs to (default: the first, LSS). It cannot be changed later.'];
        }

        foreach ($this->words() as $field => $max) {
            $properties["{$field}_ml"] = ['type' => ['string', 'null'], 'maxLength' => $max, 'description' => 'In Malayalam.'];
            $properties["{$field}_en"] = ['type' => ['string', 'null'], 'maxLength' => $max, 'description' => 'In English.'];
        }

        $properties += $this->fields();
        $picture = $this->picture();

        if ($picture !== null) {
            $name = $picture['argument'];
            $properties[$name] = self::chatFile('ChatGPT: the image the user attached. JPEG, PNG or WebP.');
            $properties["{$name}_url"] = ['type' => 'string', 'description' => 'https link to the picture.'];
            $properties["remove_{$name}"] = ['type' => 'boolean', 'description' => 'Take the current picture off.'];
        }

        return self::schema($properties);
    }

    public function handle(array $args, McpContext $context): array
    {
        if (! PanelForm::allows($context->user, $this->model())) {
            throw new ToolError("Your role does not allow changing a {$this->label()}. Ask an administrator.");
        }

        $this->refuseUnknown($args);

        $record = array_key_exists('id', $args) ? $this->find($args['id']) : null;
        $categoryId = $this->categoryFor($args, $record);
        $picture = $this->picture();
        $files = [];
        $remove = false;

        if ($picture !== null) {
            $images = $this->images($args, $picture['argument'], "{$picture['argument']}_url");
            $remove = (bool) ($args["remove_{$picture['argument']}"] ?? false);

            if (count($images) > 1 || ($images !== [] && $remove)) {
                throw new ToolError('Send one picture, or remove the current one - not both.');
            }

            if ($images !== []) {
                $files[$picture['field']] = $images[0];
            }
        }

        $input = $this->prepare($this->input($args, $record));
        [$saved, $moved] = $this->form->save($this->model(), $input, $files, $record, $categoryId);

        if ($remove && $picture !== null && $saved instanceof HasMedia) {
            $saved->clearMediaCollection($picture['collection']);
        }

        $context->summary = "{$this->label()} #{$saved->getKey()} ".($record === null ? 'created' : 'updated');

        return [
            'created' => $record === null,
            'record' => ContentPresenter::present($saved->fresh() ?? $saved),
            ...($moved > 0 ? ['students_moved_to_another_exam_category' => $moved] : []),
        ];
    }

    /**
     * The whole form: what the record holds (or a new one's defaults) with the
     * arguments that were sent laid over it.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function input(array $args, ?Model $record): array
    {
        $input = $record === null ? $this->defaults() : PanelForm::values($record);

        foreach (array_keys($this->fields()) as $field) {
            if (array_key_exists($field, $args)) {
                $input[$field] = $args[$field];
            }
        }

        foreach (array_keys($this->words()) as $field) {
            $text = is_array($input[$field] ?? null) ? $input[$field] : [];

            foreach (['ml', 'en'] as $locale) {
                if (array_key_exists("{$field}_{$locale}", $args)) {
                    $text[$locale] = $args["{$field}_{$locale}"];
                }
            }

            $text = array_filter($text, static fn (mixed $v): bool => $v !== null && $v !== '');
            $input[$field] = $text === [] ? null : $text;
        }

        return $input;
    }

    private function find(mixed $id): Model
    {
        return (is_numeric($id) ? $this->model()::query()->find((int) $id) : null)
            ?? throw new ToolError("There is no {$this->label()} with that id.");
    }

    /** @param  array<string, mixed>  $args */
    private function categoryFor(array $args, ?Model $record): ?int
    {
        if (! $this->perCategory()) {
            return null;
        }

        $asked = $args['exam_category_id'] ?? null;

        if ($record !== null) {
            $own = $record->getAttribute('exam_category_id') ?? ExamCategory::defaultId();

            if ($asked !== null && (int) $asked !== $own) {
                throw new ToolError("This {$this->label()} belongs to exam category #{$own} and cannot be moved to another. Add a new one there instead.");
            }

            return $own;
        }

        if ($asked !== null && (! is_numeric($asked) || ! ExamCategory::query()->whereKey((int) $asked)->exists())) {
            throw new ToolError('That exam category does not exist. See list_lookups.');
        }

        return $asked === null ? ExamCategory::defaultId() : (int) $asked;
    }

    /**
     * A misspelt field is refused, not ignored: the assistant would otherwise
     * report a change that never happened.
     *
     * @param  array<string, mixed>  $args
     */
    private function refuseUnknown(array $args): void
    {
        $unknown = array_diff(array_keys($args), array_keys($this->inputSchema()['properties']));

        if ($unknown !== []) {
            throw new ToolError('Unknown field(s): '.implode(', ', $unknown).'.');
        }

        if (array_keys($args) === ['id']) {
            throw new ToolError('Send at least one field to change.');
        }
    }

    private function perCategory(): bool
    {
        return in_array(HasExamCategory::class, class_uses_recursive($this->model()), true);
    }
}
