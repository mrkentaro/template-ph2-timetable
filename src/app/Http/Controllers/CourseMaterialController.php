<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseMaterial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\File;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CourseMaterialController extends Controller
{
    public function download(Course $course): StreamedResponse
    {
        $material = $course->material()->firstOrFail();

        Gate::authorize('download', $material);

        $disk = Storage::disk('course_materials');

        if ($disk->missing($material->path)) {
            abort(404);
        }

        return $disk->download(
            $material->path,
            $material->original_name,
            ['Content-Type' => $material->mime_type]
        );
    }

    public function store(Request $request, Course $course): RedirectResponse
    {
        $file = $this->validatedFile($request);

        if ($course->material()->exists()) {
            return back()->withErrors([
                'material' => 'この授業にはすでに資料が登録されています。',
            ]);
        }

        $path = null;

        try {
            // 元ファイル名は使わず、Laravelが生成するランダム名で保存する。
            $path = $this->storeFile($course, $file);

            DB::transaction(function () use ($course, $file, $path) {
                $course->material()->create([
                    'path' => $path,
                    'original_name' => $this->safeOriginalName(
                        $file->getClientOriginalName()
                    ),
                    'mime_type' => $file->getMimeType() ?? 'application/pdf',
                    'size_bytes' => $file->getSize(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                $this->deleteFailedUpload($path, $course);
            }

            report($exception);

            return back()->withErrors([
                'material' => '資料の登録に失敗しました。時間をおいて再度お試しください。',
            ]);
        }

        return redirect('/courses/'.$course->id)
            ->with('success', '授業資料を登録しました。');
    }

    public function update(Request $request, Course $course): RedirectResponse
    {
        $file = $this->validatedFile($request);
        $material = $course->material()->firstOrFail();
        $disk = Storage::disk('course_materials');
        $newPath = null;
        $oldPath = null;

        try {
            // 新しいPDFとDB更新が成功するまで古いPDFは削除しない。
            $newPath = $this->storeFile($course, $file);

            DB::transaction(function () use (
                $material,
                $file,
                $newPath,
                &$oldPath
            ) {
                $lockedMaterial = CourseMaterial::query()
                    ->whereKey($material->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $oldPath = $lockedMaterial->path;
                $lockedMaterial->update([
                    'path' => $newPath,
                    'original_name' => $this->safeOriginalName(
                        $file->getClientOriginalName()
                    ),
                    'mime_type' => $file->getMimeType() ?? 'application/pdf',
                    'size_bytes' => $file->getSize(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($newPath !== null) {
                $this->deleteFailedUpload($newPath, $course);
            }

            report($exception);

            return back()->withErrors([
                'material' => '資料の差し替えに失敗しました。古い資料はそのまま利用できます。',
            ]);
        }

        if ($oldPath !== null) {
            try {
                $disk->delete($oldPath);
            } catch (Throwable $exception) {
                // 古いファイルの残存はダウンロードに影響しないため、記録して処理を継続する。
                Log::warning('差し替え前の授業資料を削除できませんでした。', [
                    'course_id' => $course->id,
                    'path' => $oldPath,
                    'exception' => $exception,
                ]);
            }
        }

        return redirect('/courses/'.$course->id)
            ->with('success', '授業資料を差し替えました。');
    }

    private function validatedFile(Request $request): UploadedFile
    {
        $request->validate([
            'material' => [
                'required',
                File::types(['pdf'])->extensions(['pdf'])->max(5 * 1024),
            ],
        ], [
            'material.required' => 'PDFファイルを選択してください。',
            'material.mimes' => 'PDF形式のファイルを指定してください。',
            'material.extensions' => 'PDF形式のファイルを指定してください。',
            'material.max' => '資料は5MB以内にしてください。',
        ]);

        return $request->file('material');
    }

    private function storeFile(Course $course, UploadedFile $file): string
    {
        $path = Storage::disk('course_materials')
            ->putFile((string) $course->id, $file);

        if (! is_string($path)) {
            throw new RuntimeException('授業資料をStorageに保存できませんでした。');
        }

        return $path;
    }

    private function deleteFailedUpload(string $path, Course $course): void
    {
        try {
            Storage::disk('course_materials')->delete($path);
        } catch (Throwable $cleanupException) {
            Log::warning('失敗したアップロードファイルを削除できませんでした。', [
                'course_id' => $course->id,
                'path' => $path,
                'exception' => $cleanupException,
            ]);
        }
    }

    private function safeOriginalName(string $name): string
    {
        $basename = basename(str_replace('\\', '/', $name));
        $withoutControlCharacters = preg_replace('/[\x00-\x1F\x7F]/u', '', $basename);
        $safeName = mb_substr($withoutControlCharacters ?? '', 0, 255);

        return $safeName !== '' ? $safeName : 'material.pdf';
    }
}
