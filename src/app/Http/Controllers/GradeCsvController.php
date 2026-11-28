<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\File;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class GradeCsvController extends Controller
{
    private const HEADER = ['メールアドレス', '氏名', '成績'];

    public function download(Course $course): StreamedResponse
    {
        $entries = $course->approvedEntries()
            ->with('user:id,name,email')
            ->get()
            ->sortBy(fn ($entry) => $entry->user->email)
            ->values();

        return response()->streamDownload(
            function () use ($entries) {
                $stream = fopen('php://output', 'w');

                // ExcelでUTF-8として開けるようにBOMを付ける。
                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, self::HEADER, ',', '"', '', "\r\n");

                foreach ($entries as $entry) {
                    fputcsv($stream, [
                        $this->protectSpreadsheetCell($entry->user->email),
                        $this->protectSpreadsheetCell($entry->user->name),
                        $entry->grade ?? '',
                    ], ',', '"', '', "\r\n");
                }

                fclose($stream);
            },
            'course-'.$course->id.'-roster.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function import(Request $request, Course $course): RedirectResponse
    {
        $validated = $request->validate(
            [
                'grades_csv' => [
                    'required',
                    File::types(['csv'])
                        ->extensions(['csv'])
                        ->encoding('utf-8')
                        ->max(2 * 1024),
                ],
            ],
            [
                'grades_csv.required' => 'CSVファイルを選択してください。',
                'grades_csv.file' => 'CSVファイルを選択してください。',
                'grades_csv.mimes' => 'CSVファイルのみ登録できます。',
                'grades_csv.extensions' => '拡張子がcsvのファイルを選択してください。',
                'grades_csv.encoding' => 'UTF-8のCSVファイルを選択してください。',
                'grades_csv.max' => 'CSVファイルは2MB以内にしてください。',
            ]
        );

        $contents = file_get_contents($validated['grades_csv']->getRealPath());

        if ($contents === false || ! mb_check_encoding($contents, 'UTF-8')) {
            return back()->with('csv_errors', ['CSVファイルをUTF-8で読み込めませんでした。']);
        }

        [$updates, $errors] = $this->parseCsv($contents, $course);

        if ($errors !== []) {
            return back()->with('csv_errors', $errors);
        }

        try {
            DB::transaction(function () use ($updates, $course) {
                foreach ($updates as $update) {
                    $entry = TimetableEntry::query()
                        ->whereKey($update['entry_id'])
                        ->where('course_id', $course->id)
                        ->where('status', 'approved')
                        ->lockForUpdate()
                        ->first();

                    if (! $entry) {
                        throw new RuntimeException(
                            $update['row'].'行目：履修状態が変更されたため登録できません。'
                        );
                    }

                    $entry->update(['grade' => $update['grade']]);
                }
            });
        } catch (RuntimeException $exception) {
            return back()->with('csv_errors', [$exception->getMessage()]);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('csv_errors', [
                '成績登録中にエラーが発生したため、1件も登録されませんでした。',
            ]);
        }

        return redirect('/courses/'.$course->id)
            ->with('success', count($updates).'件の成績を登録しました。');
    }

    /**
     * @return array{
     *     0: array<int, array{row: int, entry_id: int, grade: string}>,
     *     1: array<int, string>
     * }
     */
    private function parseCsv(string $contents, Course $course): array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $contents);
        rewind($stream);

        $header = fgetcsv($stream, null, ',', '"', '');

        if ($header !== self::HEADER) {
            fclose($stream);

            return [[], ['1行目：ヘッダーは「メールアドレス,氏名,成績」にしてください。']];
        }

        $records = [];
        $rowNumber = 1;

        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rowNumber++;

            if (count($row) !== 3) {
                $records[] = [
                    'row' => $rowNumber,
                    'email' => '',
                    'grade' => '',
                    'errors' => ['列数が3列ではありません。'],
                ];

                continue;
            }

            $email = $this->restoreSpreadsheetCell((string) $row[0]);
            $grade = (string) $row[2];
            $rowErrors = [];

            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $rowErrors[] = 'メールアドレスの形式が不正です。';
            }

            if (! in_array($grade, ['A', 'B', 'C', 'D', 'F'], true)) {
                $rowErrors[] = '成績はA・B・C・D・Fのいずれかを入力してください。';
            }

            $records[] = [
                'row' => $rowNumber,
                'email' => $email,
                'grade' => $grade,
                'errors' => $rowErrors,
            ];
        }

        fclose($stream);

        if ($records === []) {
            return [[], ['2行目：成績データがありません。']];
        }

        $this->validateDuplicates($records);

        $validEmails = collect($records)
            ->filter(fn (array $record): bool => $record['errors'] === [])
            ->pluck('email')
            ->unique()
            ->values();
        $usersByEmail = User::query()
            ->whereIn('email', $validEmails)
            ->get(['id', 'email'])
            ->keyBy('email');
        $approvedEntriesByUser = TimetableEntry::query()
            ->where('course_id', $course->id)
            ->where('status', 'approved')
            ->whereIn('user_id', $usersByEmail->pluck('id'))
            ->get(['id', 'user_id'])
            ->keyBy('user_id');
        $updates = [];
        $errors = [];

        foreach ($records as $record) {
            $rowErrors = $record['errors'];

            if ($rowErrors === []) {
                $user = $usersByEmail->get($record['email']);

                if (! $user) {
                    $rowErrors[] = '存在しないメールアドレスです。';
                } else {
                    $entry = $approvedEntriesByUser->get($user->id);

                    if (! $entry) {
                        $rowErrors[] = 'この授業の承認済み履修者ではありません。';
                    } else {
                        $updates[] = [
                            'row' => $record['row'],
                            'entry_id' => $entry->id,
                            'grade' => $record['grade'],
                        ];
                    }
                }
            }

            foreach ($rowErrors as $rowError) {
                $errors[] = $record['row'].'行目：'.$rowError;
            }
        }

        return [$updates, $errors];
    }

    /** @param array<int, array{row: int, email: string, grade: string, errors: array<int, string>}> $records */
    private function validateDuplicates(array &$records): void
    {
        $emailCounts = [];

        foreach ($records as $record) {
            if ($record['email'] !== '') {
                $normalizedEmail = mb_strtolower($record['email'], 'UTF-8');
                $emailCounts[$normalizedEmail] = ($emailCounts[$normalizedEmail] ?? 0) + 1;
            }
        }

        foreach ($records as &$record) {
            $normalizedEmail = mb_strtolower($record['email'], 'UTF-8');

            if ($record['email'] !== '' && ($emailCounts[$normalizedEmail] ?? 0) > 1) {
                $record['errors'][] = 'メールアドレスがCSV内で重複しています。';
            }
        }
        unset($record);
    }

    private function protectSpreadsheetCell(string $value): string
    {
        $singleLineValue = preg_replace('/[\r\n]+/u', ' ', $value) ?? '';

        if (preg_match('/^\s*[=+\-@]/u', $singleLineValue) === 1) {
            return "'".$singleLineValue;
        }

        return $singleLineValue;
    }

    private function restoreSpreadsheetCell(string $value): string
    {
        if (preg_match('/^\'(\s*[=+\-@].*)$/u', $value, $matches) === 1) {
            return $matches[1];
        }

        return $value;
    }
}
