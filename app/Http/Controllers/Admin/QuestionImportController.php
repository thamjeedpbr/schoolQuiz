<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exports\QuestionTemplateExport;
use App\Models\Question;
use App\Models\Subject;
use App\Services\Import\QuestionImporter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Bulk-adding questions from a spreadsheet, inside the panel.
 *
 * The console command (`questions:import`) stays for whoever has shell access;
 * this is the same importer behind an upload form, because the person holding a
 * folder of past papers is an editor with a browser, not a terminal.
 *
 * Content editors may use it - importing is writing questions, and everything
 * imported lands as a DRAFT whatever the sheet says, so nothing reaches a
 * student without the publish step an editor does not have.
 */
final class QuestionImportController extends AdminController
{
    public function form(): View
    {
        $this->authorize('create', Question::class);

        return $this->view('questions.import', [
            'subjectCodes' => Subject::query()->active()->ordered()->get()
                ->map(fn (Subject $s): string => $s->code.' — '.$s->translate('name'))
                ->all(),
        ]);
    }

    public function store(Request $request, QuestionImporter $importer): RedirectResponse
    {
        $this->authorize('create', Question::class);

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        // Stored with its real extension before reading: the spreadsheet reader
        // picks its parser from the extension, and PHP's upload tmp file has none.
        $file = $request->file('file');
        $path = $file->storeAs(
            'imports',
            uniqid('questions_').'.'.$file->getClientOriginalExtension(),
            'local',
        );

        try {
            $result = $importer->import(Storage::disk('local')->path($path));
        } finally {
            // The upload is not an archive. Keeping every sheet ever uploaded is
            // how a disk fills up three months after everyone forgot this exists.
            Storage::disk('local')->delete($path);
        }

        return redirect()
            ->route('admin.questions.import.form')
            ->with('import_summary', $result->summary())
            ->with('import_errors', $result->errors)
            ->with('import_imported', $result->total());
    }

    public function template(): BinaryFileResponse
    {
        $this->authorize('create', Question::class);

        return Excel::download(new QuestionTemplateExport, 'question-import-template.xlsx');
    }
}
