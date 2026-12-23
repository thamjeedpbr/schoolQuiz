<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\Badge;
use App\Models\Banner;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Reward;
use App\Models\Subject;
use App\Models\User;
use App\Services\Mcp\ImageAttacher;
use App\Services\Mcp\McpAccess;
use App\Services\Mcp\PanelForm;
use App\Services\Mcp\ToolError;
use App\Services\Mcp\UploadLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/**
 * The page behind get_upload_link. The signature is the credential: it names
 * one target and one user and expires (UploadLinks), and the user's panel
 * access is re-checked on every request. Browsers get a small form; a
 * non-browser POST (curl from Claude Code) gets JSON.
 */
final class UploadController extends Controller
{
    public function __invoke(Request $request, string $target, int $id, ImageAttacher $attach, PanelForm $form): Response|JsonResponse
    {
        $user = User::query()->find($request->integer('user'));
        [$allowed, $reason] = McpAccess::check($user);
        $subject = UploadLinks::subject($target, $id);

        abort_unless($allowed && $user !== null, 403, (string) $reason);
        abort_if($subject === null, 404);

        if ($subject instanceof Question) {
            abort_unless($user->can('update', $subject), 403);
        } elseif (! $subject instanceof QuestionGroup) {
            abort_unless(PanelForm::allows($user, $subject::class), 403);
        }

        $error = null;
        $done = false;

        if ($request->isMethod('post')) {
            $files = array_values(array_filter(
                [...(array) $request->file('files', []), $request->file('file')],
                fn (mixed $f): bool => $f instanceof UploadedFile,
            ));

            try {
                if ($files === []) {
                    throw new ToolError('Choose a picture to upload.');
                }

                match (true) {
                    $subject instanceof Question => count($files) === 1
                        ? $attach->questionImage($subject, $files[0])
                        : throw new ToolError('A question has one picture - choose one file.'),
                    $subject instanceof Banner, $subject instanceof Subject, $subject instanceof Badge, $subject instanceof Reward => count($files) === 1
                        ? $form->setPicture($subject, $files[0])
                        : throw new ToolError('Only one picture fits here - choose one file.'),
                    $target === 'group_icon' => count($files) === 1
                        ? $attach->groupFiles($subject, $files[0], [])
                        : throw new ToolError('A group has one icon - choose one file.'),
                    default => $attach->groupFiles($subject, null, $files),
                };

                $done = true;
            } catch (ToolError $e) {
                $errors = $e->details['errors'] ?? [];
                $error = is_array($errors) && $errors !== [] ? implode(' ', array_merge(...array_values($errors))) : $e->getMessage();
            }

            if (! $request->acceptsHtml() || $request->wantsJson()) {
                return response()->json($done
                    ? ['uploaded' => count($files), 'for' => $target, 'id' => $id]
                    : ['error' => $error], $done ? 200 : 422);
            }
        }

        return response()->view('admin.mcp.upload', [
            'target' => $target,
            'label' => match (true) {
                $subject instanceof QuestionGroup => $subject->name,
                $subject instanceof Banner => $subject->translate('title') ?? "Banner #{$subject->id}",
                $subject instanceof Subject => $subject->translate('name') ?? "Subject #{$subject->id}",
                $subject instanceof Badge => $subject->translate('name') ?? "Badge #{$subject->id}",
                $subject instanceof Reward => $subject->translate('name') ?? "Reward #{$subject->id}",
                default => "Question #{$subject->id}",
            },
            'multiple' => $target === 'group_photos',
            'accept' => $target === 'group_icon' ? 'image/png,image/webp' : 'image/jpeg,image/png,image/webp',
            'done' => $done,
            'error' => $error,
            'action' => $request->fullUrl(),
        ], $error === null ? 200 : 422);
    }
}
