<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certificate;

use App\Models\Certificate;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_download_their_own_certificate(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $certificate = $this->createCertificate($student);
        $contents = "%PDF-1.4\ncertificate fixture\n";
        Storage::fake('private')->put($certificate->pdf_path, $contents);

        // Act
        $response = $this->actingAs($student)->get(route('certificates.download', $certificate));

        // Assert
        $response->assertOk()->assertDownload(basename($certificate->pdf_path));
        $this->assertSame($contents, $response->streamedContent());
    }

    public function test_graduated_student_can_download_their_own_certificate(): void
    {
        // Arrange
        $student = User::factory()->student()->graduated()->create();
        $certificate = $this->createCertificate($student);
        Storage::fake('private')->put($certificate->pdf_path, '%PDF-1.4');

        // Act
        $response = $this->actingAs($student)->get(route('certificates.download', $certificate));

        // Assert
        $response->assertOk()->assertDownload();
    }

    public function test_assigned_coach_can_download_the_certificate(): void
    {
        // Arrange
        $certificate = $this->createCertificate(User::factory()->student()->create());
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $certificate->certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        Storage::fake('private')->put($certificate->pdf_path, '%PDF-1.4');

        // Act
        $response = $this->actingAs($coach)->get(route('certificates.download', $certificate));

        // Assert
        $response->assertOk()->assertDownload();
    }

    public function test_admin_can_download_the_certificate(): void
    {
        // Arrange
        $certificate = $this->createCertificate(User::factory()->student()->create());
        $admin = User::factory()->admin()->create();
        Storage::fake('private')->put($certificate->pdf_path, '%PDF-1.4');

        // Act
        $response = $this->actingAs($admin)->get(route('certificates.download', $certificate));

        // Assert
        $response->assertOk()->assertDownload();
    }

    public function test_another_student_cannot_download_the_certificate(): void
    {
        // Arrange
        $certificate = $this->createCertificate(User::factory()->student()->create());
        $otherStudent = User::factory()->student()->create();
        Storage::fake('private')->put($certificate->pdf_path, '%PDF-1.4');

        // Act
        $response = $this->actingAs($otherStudent)->get(route('certificates.download', $certificate));

        // Assert
        $response->assertForbidden();
    }

    public function test_unassigned_coach_cannot_download_the_certificate(): void
    {
        // Arrange
        $certificate = $this->createCertificate(User::factory()->student()->create());
        $coach = User::factory()->coach()->create();
        Storage::fake('private')->put($certificate->pdf_path, '%PDF-1.4');

        // Act
        $response = $this->actingAs($coach)->get(route('certificates.download', $certificate));

        // Assert
        $response->assertForbidden();
    }

    public function test_owner_receives_not_found_when_the_pdf_is_missing(): void
    {
        // Arrange
        $student = User::factory()->student()->create();
        $certificate = $this->createCertificate($student);
        Storage::fake('private');

        // Act
        $response = $this->actingAs($student)->get(route('certificates.download', $certificate));

        // Assert
        $response->assertNotFound();
    }

    private function createCertificate(User $student): Certificate
    {
        $enrollment = Enrollment::factory()->for($student)->passed()->create();

        return Certificate::factory()->forEnrollment($enrollment)->create();
    }
}
