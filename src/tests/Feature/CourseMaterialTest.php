<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CourseMaterialTest extends TestCase
{
    use DatabaseTransactions;

    public function test_承認済み履修者はPDFをダウンロードできる(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $this->entry($student, $course, 'approved');
        $material = $this->material($course, 'lecture.pdf');

        $this->actingAs($student)
            ->get('/courses/'.$course->id.'/material/download')
            ->assertOk()
            ->assertDownload('lecture.pdf');

        Storage::disk('course_materials')->assertExists($material->path);
    }

    public function test_管理者は履修していなくてもPDFをダウンロードできる(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $this->material($course, 'admin-check.pdf');

        $this->actingAs($admin)
            ->get('/courses/'.$course->id.'/material/download')
            ->assertOk()
            ->assertDownload('admin-check.pdf');
    }

    public function test_未履修の学生はURLを直接指定してもダウンロードできない(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $this->material($course);

        $this->actingAs($student)
            ->get('/courses/'.$course->id.'/material/download')
            ->assertForbidden();
    }

    public function test_申請中の学生はPDFをダウンロードできない(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $this->entry($student, $course, 'pending');
        $this->material($course);

        $this->actingAs($student)
            ->get('/courses/'.$course->id.'/material/download')
            ->assertForbidden();
    }

    public function test_却下済みの学生はPDFをダウンロードできない(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $this->entry($student, $course, 'rejected');
        $this->material($course);

        $this->actingAs($student)
            ->get('/courses/'.$course->id.'/material/download')
            ->assertForbidden();
    }

    public function test_未ログインでは資料をダウンロードできない(): void
    {
        Storage::fake('course_materials');
        $course = $this->course();
        $this->material($course);

        $this->get('/courses/'.$course->id.'/material/download')
            ->assertRedirect('/login');
    }

    public function test_承認済み学生の授業詳細画面が正常に表示される(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $this->entry($student, $course, 'approved');
        $this->material($course, 'student-material.pdf');

        $this->actingAs($student)
            ->get('/courses/'.$course->id)
            ->assertOk()
            ->assertSeeText('student-material.pdf')
            ->assertSeeText('資料をダウンロード');
    }

    public function test_管理者はPDFを差し替えられる(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $oldMaterial = $this->material($course, 'old.pdf');
        $oldPath = $oldMaterial->path;

        $this->actingAs($admin)
            ->put('/admin/courses/'.$course->id.'/material', [
                'material' => $this->pdf('new.pdf'),
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', '授業資料を差し替えました。');

        $newMaterial = $oldMaterial->fresh();

        $this->assertNotNull($newMaterial);
        $this->assertSame('new.pdf', $newMaterial->original_name);
        $this->assertNotSame($oldPath, $newMaterial->path);
        $this->assertSame(
            1,
            CourseMaterial::where('course_id', $course->id)->count()
        );
        Storage::disk('course_materials')->assertMissing($oldPath);
        Storage::disk('course_materials')->assertExists($newMaterial->path);
    }

    public function test_学生はPDFを差し替えられない(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $material = $this->material($course, 'old.pdf');

        $this->actingAs($student)
            ->put('/admin/courses/'.$course->id.'/material', [
                'material' => $this->pdf('new.pdf'),
            ])
            ->assertForbidden();

        $this->assertSame('old.pdf', $material->fresh()->original_name);
        Storage::disk('course_materials')->assertExists($material->path);
    }

    public function test_不正な差し替えで既存資料が失われない(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $material = $this->material($course, 'old.pdf');

        $this->actingAs($admin)
            ->from('/courses/'.$course->id)
            ->put('/admin/courses/'.$course->id.'/material', [
                'material' => UploadedFile::fake()->createWithContent(
                    'invalid.txt',
                    '不正なファイル'
                ),
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasErrors('material');

        $unchangedMaterial = $material->fresh();

        $this->assertSame('old.pdf', $unchangedMaterial->original_name);
        $this->assertSame($material->path, $unchangedMaterial->path);
        Storage::disk('course_materials')->assertExists($material->path);
        Storage::disk('course_materials')->assertCount((string) $course->id, 1);
    }

    public function test_5MBを超えるPDFは登録できない(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $largePdf = UploadedFile::fake()->create(
            'large.pdf',
            5121,
            'application/pdf'
        );

        $this->actingAs($admin)
            ->from('/courses/'.$course->id)
            ->post('/admin/courses/'.$course->id.'/material', [
                'material' => $largePdf,
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasErrors('material');

        $this->assertDatabaseMissing('course_materials', [
            'course_id' => $course->id,
        ]);
        Storage::disk('course_materials')->assertDirectoryEmpty('/');
    }

    public function test_5MBのPDFは登録できる(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $maximumSizePdf = UploadedFile::fake()->create(
            'maximum-size.pdf',
            5120,
            'application/pdf'
        );

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/material', [
                'material' => $maximumSizePdf,
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasNoErrors();

        $material = CourseMaterial::where('course_id', $course->id)
            ->firstOrFail();
        Storage::disk('course_materials')->assertExists($material->path);
    }

    public function test_拡張子だけをPDFにした不正ファイルは登録できない(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $temporaryPath = tempnam(sys_get_temp_dir(), 'fake-pdf-');
        file_put_contents($temporaryPath, 'これはテキストファイルです。');
        $fakePdf = new UploadedFile(
            $temporaryPath,
            'fake.pdf',
            'application/pdf',
            null,
            true
        );

        try {
            $this->actingAs($admin)
                ->from('/courses/'.$course->id)
                ->post('/admin/courses/'.$course->id.'/material', [
                    'material' => $fakePdf,
                ])
                ->assertRedirect('/courses/'.$course->id)
                ->assertSessionHasErrors('material');
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }

        $this->assertDatabaseMissing('course_materials', [
            'course_id' => $course->id,
        ]);
    }

    public function test_未ログインでは資料をアップロードできない(): void
    {
        Storage::fake('course_materials');
        $course = $this->course();

        $this->post('/admin/courses/'.$course->id.'/material', [
            'material' => $this->pdf('lecture.pdf'),
        ])->assertRedirect('/login');

        $this->assertDatabaseMissing('course_materials', [
            'course_id' => $course->id,
        ]);
    }

    public function test_資料が存在しない場合は404になる(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->get('/courses/'.$course->id.'/material/download')
            ->assertNotFound();
    }

    public function test_未履修学生の授業詳細画面に資料名を表示しない(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $this->material($course, 'secret-material.pdf');

        $this->actingAs($student)
            ->get('/courses/'.$course->id)
            ->assertOk()
            ->assertDontSeeText('secret-material.pdf')
            ->assertSeeText('履修承認後に利用できます。');
    }

    public function test_資料は公開StorageのURLから取得できない(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();
        $this->entry($student, $course, 'approved');
        $material = $this->material($course);

        $this->actingAs($student)
            ->get('/storage/course-materials/'.$material->path)
            ->assertForbidden();
    }

    public function test_管理者はPDFをアップロードできる(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $file = $this->pdf('lecture.pdf');

        $this->actingAs($admin)
            ->post('/admin/courses/'.$course->id.'/material', [
                'material' => $file,
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', '授業資料を登録しました。');

        $material = CourseMaterial::where('course_id', $course->id)->firstOrFail();

        $this->assertSame('lecture.pdf', $material->original_name);
        $this->assertStringNotContainsString('lecture.pdf', $material->path);
        Storage::disk('course_materials')->assertExists($material->path);
    }

    public function test_学生はPDFをアップロードできない(): void
    {
        Storage::fake('course_materials');
        $student = $this->user();
        $course = $this->course();

        $this->actingAs($student)
            ->post('/admin/courses/'.$course->id.'/material', [
                'material' => $this->pdf('lecture.pdf'),
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('course_materials', [
            'course_id' => $course->id,
        ]);
        Storage::disk('course_materials')->assertDirectoryEmpty('/');
    }

    public function test_PDF以外のファイルは登録できない(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();
        $invalidFile = UploadedFile::fake()->createWithContent(
            'not-pdf.txt',
            'これはPDFではありません。'
        );

        $this->actingAs($admin)
            ->from('/courses/'.$course->id)
            ->post('/admin/courses/'.$course->id.'/material', [
                'material' => $invalidFile,
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasErrors('material');

        $this->assertDatabaseMissing('course_materials', [
            'course_id' => $course->id,
        ]);
        Storage::disk('course_materials')->assertDirectoryEmpty('/');
    }

    public function test_同じ授業に最初の登録を二重送信しても二件登録されない(): void
    {
        Storage::fake('course_materials');
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)->post(
            '/admin/courses/'.$course->id.'/material',
            ['material' => $this->pdf('first.pdf')]
        )->assertRedirect('/courses/'.$course->id);

        $firstMaterial = CourseMaterial::where('course_id', $course->id)
            ->firstOrFail();

        $this->actingAs($admin)
            ->from('/courses/'.$course->id)
            ->post('/admin/courses/'.$course->id.'/material', [
                'material' => $this->pdf('second.pdf'),
            ])
            ->assertRedirect('/courses/'.$course->id)
            ->assertSessionHasErrors('material');

        $this->assertSame(
            1,
            CourseMaterial::where('course_id', $course->id)->count()
        );
        Storage::disk('course_materials')->assertExists($firstMaterial->path);
    }

    public function test_管理者の授業詳細画面が正常に表示される(): void
    {
        $admin = $this->user(true);
        $course = $this->course();

        $this->actingAs($admin)
            ->get('/courses/'.$course->id)
            ->assertOk()
            ->assertSeeText('授業資料')
            ->assertSeeText('PDF資料（5MB以内）')
            ->assertSeeText('資料を登録');
    }

    private function user(bool $isAdmin = false): User
    {
        $user = User::create([
            'name' => $isAdmin ? '資料テスト管理者' : '資料テスト学生',
            'email' => Str::uuid().'@example.com',
            'password' => Hash::make('password123'),
        ]);
        $user->is_admin = $isAdmin;
        $user->save();

        return $user;
    }

    private function course(): Course
    {
        $code = 'MAT-'.Str::upper(Str::random(10));
        $id = DB::table('courses')->insertGetId([
            'code' => $code,
            'name' => $code.' 資料テスト授業',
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

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"
        );
    }

    private function entry(
        User $user,
        Course $course,
        string $status
    ): TimetableEntry {
        return TimetableEntry::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'status' => $status,
            'decided_at' => $status === 'pending' ? null : now(),
        ]);
    }

    private function material(
        Course $course,
        string $originalName = 'material.pdf'
    ): CourseMaterial {
        $path = $course->id.'/'.Str::uuid().'.pdf';
        $contents = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        Storage::disk('course_materials')->put($path, $contents);

        return CourseMaterial::create([
            'course_id' => $course->id,
            'path' => $path,
            'original_name' => $originalName,
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen($contents),
        ]);
    }
}
