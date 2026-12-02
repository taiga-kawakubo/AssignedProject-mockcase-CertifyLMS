<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnrollmentNote\StoreRequest;
use App\Http\Requests\EnrollmentNote\UpdateRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * コーチ・管理者向けの受講登録内部メモの作成・編集・削除を扱うController。
 * 操作可否はPolicyで判定し、操作後は対象の受講登録詳細へ戻る。
 */
class EnrollmentNoteController extends Controller
{
    public function store(StoreRequest $request, Enrollment $enrollment): RedirectResponse
    {
        $this->authorize('create', [EnrollmentNote::class, $enrollment]);

        $validated = $request->validated();

        $enrollment->notes()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['body'],
        ]);

        return redirect()
            ->route('enrollments.show', $enrollment)
            ->with('success', '新しいメモを作成しました。');
    }

    public function edit(EnrollmentNote $note): View
    {
        $this->authorize('update', $note);

        return view('enrollment-note.edit', ['note' => $note]);
    }

    public function update(UpdateRequest $request, EnrollmentNote $note): RedirectResponse
    {
        $this->authorize('update', $note);

        $validated = $request->validated();

        $note->update([
            'body' => $validated['body'],
        ]);

        return redirect()
            ->route('enrollments.show', $note->enrollment)
            ->with('success', 'メモを更新しました');
    }

    public function destroy(EnrollmentNote $note): RedirectResponse
    {
        $this->authorize('delete', $note);

        $enrollment = $note->enrollment;

        $note->delete();

        return redirect()
            ->route('enrollments.show', $enrollment)
            ->with('success', 'メモを削除しました');
    }
}
