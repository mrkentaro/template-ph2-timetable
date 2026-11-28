<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class GradeCsvTest extends TestCase
{
    use DatabaseTransactions;

    public function test_管理者は_cs_vをダウンロードできる(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->get('/admin/courses/'.$course->id.'/roster.csv')
            ->assertOk()
            ->assertDownload('course-'.$course->id.'-roster.csv')
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_学生は_cs_vをダウンロードできない(): void
    {
        $student = $this->user();
        $course = $this->course();

        $this->actingAs($student)
            ->get('/admin/courses/'.$course->id.'/roster.csv')
            ->assertForbidden();
    }

    public function test_未ログインでは_cs_vをダウンロードできない(): void
    {
        $course = $this->course();

        $this->get('/admin/courses/'.$course->id.'/roster.csv')
            ->assertRedirect('/login');
    }

    public function test_cs_vには承認済み履修者だけが含まれる(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $approved = $this->user(email: 'approved@example.com');
        $pending = $this->user(email: 'pending@example.com');
        $rejected = $this->user(email: 'rejected@example.com');
        $this->entry($approved, $course, 'approved', 'A');
        $this->entry($pending, $course, 'pending');
        $this->entry($rejected, $course, 'rejected');

        $content = $this->actingAs($admin)
            ->get('/admin/courses/'.$course->id.'/roster.csv')
            ->streamedContent();

        $rows = $this->csvRows($content);

        $this->assertCount(2, $rows);
        $this->assertSame(['メールアドレス', '氏名', '成績'], $rows[0]);
        $this->assertSame('approved@example.com', $rows[1][0]);
        $this->assertSame('A', $rows[1][2]);
        $this->assertStringNotContainsString('pending@example.com', $content);
        $this->assertStringNotContainsString('rejected@example.com', $content);
    }

    public function test_cs_vは_ut_f8_bo_m付きで_crl_f改行になっている(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $this->entry($this->user(), $course, 'approved');

        $content = $this->actingAs($admin)
            ->get('/admin/courses/'.$course->id.'/roster.csv')
            ->streamedContent();

        $this->assertSame("\xEF\xBB\xBF", substr($content, 0, 3));
        $this->assertTrue(mb_check_encoding($content, 'UTF-8'));
        $this->assertStringContainsString("\r\n", $content);
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $content));
    }

    public function test_cs_vインジェクションになる値は無害化される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $student = $this->user(name: '=SUM(1,1)');
        $this->entry($student, $course, 'approved');

        $content = $this->actingAs($admin)
            ->get('/admin/courses/'.$course->id.'/roster.csv')
            ->streamedContent();

        $rows = $this->csvRows($content);

        $this->assertSame("'=SUM(1,1)", $rows[1][1]);
    }

    public function test_管理者の授業詳細画面が正常に表示される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->get('/courses/'.$course->id)
            ->assertOk()
            ->assertSeeText('履修者名簿・成績CSV')
            ->assertSeeText('名簿CSVをダウンロード')
            ->assertSeeText('成績入力済みCSV（UTF-8・2MB以内）')
            ->assertSeeText('成績を一括登録');
    }

    public function test_学生の授業詳細画面に_cs_v操作を表示しない(): void
    {
        $student = $this->user();
        $course = $this->course();

        $this->actingAs($student)
            ->get('/courses/'.$course->id)
            ->assertOk()
            ->assertDontSeeText('履修者名簿・成績CSV')
            ->assertDontSeeText('成績を一括登録');
    }

    public function test_正しい_cs_vから成績を一括登録できる(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $studentA = $this->user(email: 'student-a@example.com');
        $studentB = $this->user(email: 'student-b@example.com');
        $entryA = $this->entry($studentA, $course, 'approved');
        $entryB = $this->entry($studentB, $course, 'approved');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    ['student-a@example.com', $studentA->name, 'A'],
                    ['student-b@example.com', $studentB->name, 'C'],
                ]),
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', '2件の成績を登録しました。');

        $this->assertSame('A', $entryA->fresh()->grade);
        $this->assertSame('C', $entryB->fresh()->grade);
    }

    public function test_学生は成績_cs_vを登録できない(): void
    {
        $student = $this->user(email: 'student@example.com');
        $course = $this->course();
        $entry = $this->entry($student, $course, 'approved');

        $this->actingAs($student)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$student->email, $student->name, 'A'],
                ]),
            ])
            ->assertForbidden();

        $this->assertNull($entry->fresh()->grade);
    }

    public function test_未ログインでは成績_cs_vを登録できない(): void
    {
        $student = $this->user(email: 'student@example.com');
        $course = $this->course();
        $entry = $this->entry($student, $course, 'approved');

        $this->post('/admin/courses/'.$course->id.'/grades/import', [
            'grades_csv' => $this->gradesCsv([
                [$student->email, $student->name, 'A'],
            ]),
        ])->assertRedirect('/login');

        $this->assertNull($entry->fresh()->grade);
    }

    public function test_不正な成績は登録できず行番号と理由が返る(): void
    {
        $admin = $this->user(true);
        $student = $this->user(email: 'student@example.com');
        $course = $this->course();
        $entry = $this->entry($student, $course, 'approved', 'B');

        $this->actingAs($admin)
            ->from('/courses/'.$course->id)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$student->email, $student->name, 'S'],
                ]),
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHas('csv_errors', function (array $errors): bool {
                return in_array(
                    '2行目：成績はA・B・C・D・Fのいずれかを入力してください。',
                    $errors,
                    true
                );
            });

        $this->assertSame('B', $entry->fresh()->grade);
    }

    public function test_空欄の成績は登録できない(): void
    {
        $admin = $this->user(true);
        $student = $this->user(email: 'student@example.com');
        $course = $this->course();
        $entry = $this->entry($student, $course, 'approved');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$student->email, $student->name, ''],
                ]),
            ])
            ->assertSessionHas('csv_errors');

        $this->assertNull($entry->fresh()->grade);
    }

    public function test_存在しないメールアドレスは拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    ['missing@example.com', '存在しない学生', 'A'],
                ]),
            ])
            ->assertSessionHas('csv_errors', function (array $errors): bool {
                return in_array(
                    '2行目：存在しないメールアドレスです。',
                    $errors,
                    true
                );
            });
    }

    public function test_未承認または未履修の学生は拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $pending = $this->user(email: 'pending@example.com');
        $rejected = $this->user(email: 'rejected@example.com');
        $notEnrolled = $this->user(email: 'not-enrolled@example.com');
        $pendingEntry = $this->entry($pending, $course, 'pending');
        $rejectedEntry = $this->entry($rejected, $course, 'rejected');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$pending->email, $pending->name, 'A'],
                    [$rejected->email, $rejected->name, 'B'],
                    [$notEnrolled->email, $notEnrolled->name, 'C'],
                ]),
            ])
            ->assertSessionHas('csv_errors', function (array $errors): bool {
                return in_array(
                    '2行目：この授業の承認済み履修者ではありません。',
                    $errors,
                    true
                ) && in_array(
                    '3行目：この授業の承認済み履修者ではありません。',
                    $errors,
                    true
                ) && in_array(
                    '4行目：この授業の承認済み履修者ではありません。',
                    $errors,
                    true
                );
            });

        $this->assertNull($pendingEntry->fresh()->grade);
        $this->assertNull($rejectedEntry->fresh()->grade);
    }

    public function test_cs_v内でメールアドレスが重複している場合は拒否される(): void
    {
        $admin = $this->user(true);
        $student = $this->user(email: 'student@example.com');
        $course = $this->course();
        $entry = $this->entry($student, $course, 'approved');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    ['student@example.com', $student->name, 'A'],
                    ['STUDENT@example.com', $student->name, 'B'],
                ]),
            ])
            ->assertSessionHas('csv_errors', function (array $errors): bool {
                return in_array(
                    '2行目：メールアドレスがCSV内で重複しています。',
                    $errors,
                    true
                ) && in_array(
                    '3行目：メールアドレスがCSV内で重複しています。',
                    $errors,
                    true
                );
            });

        $this->assertNull($entry->fresh()->grade);
    }

    public function test_ヘッダーが異なる_cs_vは拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv(
                    [['student@example.com', '学生', 'A']],
                    ['email', 'name', 'grade']
                ),
            ])
            ->assertSessionHas('csv_errors', function (array $errors): bool {
                return in_array(
                    '1行目：ヘッダーは「メールアドレス,氏名,成績」にしてください。',
                    $errors,
                    true
                );
            });
    }

    public function test_列数が3列ではない行を含む_cs_vは拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    ['student@example.com', '学生', 'A', '余分な列'],
                ]),
            ])
            ->assertSessionHas('csv_errors', function (array $errors): bool {
                return in_array('2行目：列数が3列ではありません。', $errors, true);
            });
    }

    public function test_データ行のない_cs_vは拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([]),
            ])
            ->assertSessionHas('csv_errors', function (array $errors): bool {
                return in_array('2行目：成績データがありません。', $errors, true);
            });
    }

    public function test_ut_f8以外の_cs_vは拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $shiftJisCsv = mb_convert_encoding(
            "メールアドレス,氏名,成績\r\nstudent@example.com,学生,A\r\n",
            'SJIS-win',
            'UTF-8'
        );

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => UploadedFile::fake()->createWithContent(
                    'grades.csv',
                    $shiftJisCsv
                ),
            ])
            ->assertSessionHasErrors('grades_csv');
    }

    public function test_cs_v以外のファイルは拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => UploadedFile::fake()->createWithContent(
                    'grades.txt',
                    'CSVではありません'
                ),
            ])
            ->assertSessionHasErrors('grades_csv');
    }

    public function test_2_m_bを超える_cs_vは拒否される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => UploadedFile::fake()->create(
                    'grades.csv',
                    2049,
                    'text/csv'
                ),
            ])
            ->assertSessionHasErrors('grades_csv');
    }

    public function test_不正な行が1行でもあれば全件登録されない(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $studentA = $this->user(email: 'student-a@example.com');
        $studentB = $this->user(email: 'student-b@example.com');
        $entryA = $this->entry($studentA, $course, 'approved', 'C');
        $entryB = $this->entry($studentB, $course, 'approved', 'D');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$studentA->email, $studentA->name, 'A'],
                    [$studentB->email, $studentB->name, '不正'],
                ]),
            ])
            ->assertSessionHas('csv_errors');

        $this->assertSame('C', $entryA->fresh()->grade);
        $this->assertSame('D', $entryB->fresh()->grade);
    }

    public function test_他の授業の成績は変更されない(): void
    {
        $admin = $this->user(true);
        $student = $this->user(email: 'student@example.com');
        $targetCourse = $this->course();
        $otherCourse = $this->course();
        $targetEntry = $this->entry($student, $targetCourse, 'approved', 'C');
        $otherEntry = $this->entry($student, $otherCourse, 'approved', 'F');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$targetCourse->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$student->email, $student->name, 'A'],
                ]),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('A', $targetEntry->fresh()->grade);
        $this->assertSame('F', $otherEntry->fresh()->grade);
    }

    public function test_再取込では_cs_vにある既存成績を上書きする(): void
    {
        $admin = $this->user(true);
        $student = $this->user(email: 'student@example.com');
        $course = $this->course();
        $entry = $this->entry($student, $course, 'approved', 'B');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$student->email, $student->name, 'D'],
                ]),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('D', $entry->fresh()->grade);
    }

    public function test_cs_vに含まれない学生の成績は変更されない(): void
    {
        $admin = $this->user(true);
        $course = $this->course();
        $included = $this->user(email: 'included@example.com');
        $notIncluded = $this->user(email: 'not-included@example.com');
        $includedEntry = $this->entry($included, $course, 'approved', 'B');
        $notIncludedEntry = $this->entry($notIncluded, $course, 'approved', 'C');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$included->email, $included->name, 'A'],
                ]),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('A', $includedEntry->fresh()->grade);
        $this->assertSame('C', $notIncludedEntry->fresh()->grade);
    }

    public function test_cs_vエラーの行番号と理由が画面に表示される(): void
    {
        $admin = $this->user(true);
        $student = $this->user(email: 'student@example.com');
        $course = $this->course();
        $this->entry($student, $course, 'approved');

        $this->actingAs($admin)
            ->from('/courses/'.$course->id)
            ->followingRedirects()
            ->post('/admin/courses/'.$course->id.'/grades/import', [
                'grades_csv' => $this->gradesCsv([
                    [$student->email, $student->name, 'X'],
                ]),
            ])
            ->assertOk()
            ->assertSeeText('CSVにエラーがあるため、成績は1件も登録されませんでした。')
            ->assertSeeText('2行目：成績はA・B・C・D・Fのいずれかを入力してください。');
    }

    private function user(
        bool $isAdmin = false,
        ?string $name = null,
        ?string $email = null
    ): User {
        $user = User::create([
            'name' => $name ?? ($isAdmin ? 'CSVテスト管理者' : 'CSVテスト学生'),
            'email' => $email ?? Str::uuid().'@example.com',
            'password' => Hash::make('password123'),
        ]);
        $user->is_admin = $isAdmin;
        $user->save();

        return $user;
    }

    private function course(): Course
    {
        $code = 'CSV-'.Str::upper(Str::random(10));
        $id = DB::table('courses')->insertGetId([
            'code' => $code,
            'name' => $code.' CSVテスト授業',
            'teacher' => 'テスト教員',
            'day' => 1,
            'period' => 1,
            'room' => 'テスト教室',
            'credits' => 2,
            'required' => false,
            'capacity' => 40,
        ]);

        return Course::findOrFail($id);
    }

    private function entry(
        User $user,
        Course $course,
        string $status,
        ?string $grade = null
    ): TimetableEntry {
        return TimetableEntry::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'status' => $status,
            'decided_at' => $status === 'pending' ? null : now(),
            'grade' => $grade,
        ]);
    }

    /** @return array<int, array<int, string|null>> */
    private function csvRows(string $content): array
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, substr($content, 3));
        rewind($stream);
        $rows = [];

        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }

        fclose($stream);

        return $rows;
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, string>  $header
     */
    private function gradesCsv(
        array $rows,
        array $header = ['メールアドレス', '氏名', '成績']
    ): UploadedFile {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $header, ',', '"', '', "\r\n");

        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '', "\r\n");
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return UploadedFile::fake()->createWithContent('grades.csv', $contents);
    }
}
