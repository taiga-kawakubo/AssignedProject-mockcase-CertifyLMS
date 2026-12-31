<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Services\Learning\ProgressSummary;
use App\Services\LearningProgressService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LearningProgressServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_returns_zero_when_the_certification_has_no_materials(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertInstanceOf(ProgressSummary::class, $summary);
        $this->assertSame(0, $summary->sectionsTotal);
        $this->assertSame(0, $summary->sectionsCompleted);
        $this->assertSame(0.0, $summary->sectionCompletionRatio);
        $this->assertSame(0, $summary->chaptersTotal);
        $this->assertSame(0, $summary->chaptersCompleted);
        $this->assertSame(0.0, $summary->chapterCompletionRatio);
        $this->assertSame(0, $summary->partsTotal);
        $this->assertSame(0, $summary->partsCompleted);
        $this->assertSame(0.0, $summary->partCompletionRatio);
        $this->assertSame(0.0, $summary->overallCompletionRatio);
    }

    public function test_summary_returns_zero_completion_when_no_sections_are_read(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        Section::factory()->forChapter($chapter)->published()->count(2)->create();

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertSame(2, $summary->sectionsTotal);
        $this->assertSame(0, $summary->sectionsCompleted);
        $this->assertSame(0.0, $summary->sectionCompletionRatio);
        $this->assertSame(1, $summary->chaptersTotal);
        $this->assertSame(0, $summary->chaptersCompleted);
        $this->assertSame(0.0, $summary->chapterCompletionRatio);
        $this->assertSame(1, $summary->partsTotal);
        $this->assertSame(0, $summary->partsCompleted);
        $this->assertSame(0.0, $summary->partCompletionRatio);
        $this->assertSame(0.0, $summary->overallCompletionRatio);
    }

    public function test_summary_calculates_each_level_and_uses_the_section_ratio_for_overall_progress(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $completedPart = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $completedChapter = Chapter::factory()->forPart($completedPart)->published()->create();
        $completedSection = Section::factory()->forChapter($completedChapter)->published()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($completedSection)->create();

        $incompletePart = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $readChapter = Chapter::factory()->forPart($incompletePart)->published()->create();
        $readSection = Section::factory()->forChapter($readChapter)->published()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($readSection)->create();
        $unreadChapter = Chapter::factory()->forPart($incompletePart)->published()->create();
        Section::factory()->forChapter($unreadChapter)->published()->create();

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertSame(3, $summary->sectionsTotal);
        $this->assertSame(2, $summary->sectionsCompleted);
        $this->assertSame(0.6667, $summary->sectionCompletionRatio);
        $this->assertSame(3, $summary->chaptersTotal);
        $this->assertSame(2, $summary->chaptersCompleted);
        $this->assertSame(0.6667, $summary->chapterCompletionRatio);
        $this->assertSame(2, $summary->partsTotal);
        $this->assertSame(1, $summary->partsCompleted);
        $this->assertSame(0.5, $summary->partCompletionRatio);
        $this->assertSame(0.6667, $summary->overallCompletionRatio);
    }

    public function test_summary_returns_full_completion_when_all_sections_are_read(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $chapters = Chapter::factory()->forPart($part)->published()->count(2)->create();
        foreach ($chapters as $chapter) {
            $section = Section::factory()->forChapter($chapter)->published()->create();
            SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
        }

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertSame(2, $summary->sectionsTotal);
        $this->assertSame(2, $summary->sectionsCompleted);
        $this->assertSame(1.0, $summary->sectionCompletionRatio);
        $this->assertSame(2, $summary->chaptersTotal);
        $this->assertSame(2, $summary->chaptersCompleted);
        $this->assertSame(1.0, $summary->chapterCompletionRatio);
        $this->assertSame(1, $summary->partsTotal);
        $this->assertSame(1, $summary->partsCompleted);
        $this->assertSame(1.0, $summary->partCompletionRatio);
        $this->assertSame(1.0, $summary->overallCompletionRatio);
    }

    public function test_summary_includes_empty_chapters_and_parts_in_totals_but_not_in_completed_counts(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $section = Section::factory()->forChapter($chapter)->published()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
        Chapter::factory()->forPart($part)->published()->create();
        $emptyPart = Part::factory()->forCertification($enrollment->certification)->published()->create();
        Chapter::factory()->forPart($emptyPart)->published()->create();
        Part::factory()->forCertification($enrollment->certification)->published()->create();

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertSame(1, $summary->sectionsTotal);
        $this->assertSame(1, $summary->sectionsCompleted);
        $this->assertSame(1.0, $summary->overallCompletionRatio);
        $this->assertSame(3, $summary->chaptersTotal);
        $this->assertSame(1, $summary->chaptersCompleted);
        $this->assertSame(0.3333, $summary->chapterCompletionRatio);
        $this->assertSame(3, $summary->partsTotal);
        $this->assertSame(1, $summary->partsCompleted);
        $this->assertSame(0.3333, $summary->partCompletionRatio);
    }

    public function test_summary_excludes_unpublished_ancestors_sections_and_other_certifications(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $section = Section::factory()->forChapter($chapter)->published()->create();
        $draftSection = Section::factory()->forChapter($chapter)->draft()->create();

        $draftChapter = Chapter::factory()->forPart($part)->draft()->create();
        $sectionInDraftChapter = Section::factory()->forChapter($draftChapter)->published()->create();
        $draftPart = Part::factory()->forCertification($enrollment->certification)->draft()->create();
        $chapterInDraftPart = Chapter::factory()->forPart($draftPart)->published()->create();
        $sectionInDraftPart = Section::factory()->forChapter($chapterInDraftPart)->published()->create();

        $otherPart = Part::factory()->published()->create();
        $otherChapter = Chapter::factory()->forPart($otherPart)->published()->create();
        $otherSection = Section::factory()->forChapter($otherChapter)->published()->create();
        foreach ([$section, $draftSection, $sectionInDraftChapter, $sectionInDraftPart, $otherSection] as $readSection) {
            SectionProgress::factory()->forEnrollment($enrollment)->forSection($readSection)->create();
        }

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertSame(1, $summary->sectionsTotal);
        $this->assertSame(1, $summary->sectionsCompleted);
        $this->assertSame(1, $summary->chaptersTotal);
        $this->assertSame(1, $summary->chaptersCompleted);
        $this->assertSame(1, $summary->partsTotal);
        $this->assertSame(1, $summary->partsCompleted);
        $this->assertSame(1.0, $summary->overallCompletionRatio);
    }

    public function test_summary_does_not_include_another_enrollments_read_marks(): void
    {
        // Arrange
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $otherEnrollment = Enrollment::factory()->for($certification)->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $section = Section::factory()->forChapter($chapter)->published()->create();
        SectionProgress::factory()->forEnrollment($otherEnrollment)->forSection($section)->create();

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertSame(1, $summary->sectionsTotal);
        $this->assertSame(0, $summary->sectionsCompleted);
        $this->assertSame(0, $summary->chaptersCompleted);
        $this->assertSame(0, $summary->partsCompleted);
        $this->assertSame(0.0, $summary->overallCompletionRatio);
    }

    public function test_summary_rounds_the_section_ratio_to_four_decimal_places(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $sections = Section::factory()->forChapter($chapter)->published()->count(6)->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($sections->first())->create();

        // Act
        $summary = app(LearningProgressService::class)->summarizeProgress($enrollment);

        // Assert
        $this->assertSame(0.1667, $summary->sectionCompletionRatio);
        $this->assertSame(0.1667, $summary->overallCompletionRatio);
    }

    public function test_batch_returns_an_empty_array_for_no_enrollments(): void
    {
        // Arrange
        $enrollments = new Collection;

        // Act
        $result = app(LearningProgressService::class)->batchCalculateProgress($enrollments);

        // Assert
        $this->assertSame([], $result);
    }

    public function test_batch_keeps_enrollments_with_no_published_sections_at_zero(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $section = Section::factory()->forChapter($chapter)->draft()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();

        // Act
        $result = app(LearningProgressService::class)->batchCalculateProgress(new Collection([$enrollment]));

        // Assert
        $this->assertSame([$enrollment->id => 0.0], $result);
    }

    public function test_batch_separates_enrollments_and_matches_the_single_enrollment_summary(): void
    {
        // Arrange
        $certification = Certification::factory()->published()->create();
        $firstEnrollment = Enrollment::factory()->for($certification)->learning()->create();
        $secondEnrollment = Enrollment::factory()->for($certification)->learning()->create();
        $excludedEnrollment = Enrollment::factory()->for($certification)->learning()->create();
        $emptyEnrollment = Enrollment::factory()->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        $sections = Section::factory()->forChapter($chapter)->published()->count(3)->create();
        SectionProgress::factory()->forEnrollment($firstEnrollment)->forSection($sections[0])->create();
        SectionProgress::factory()->forEnrollment($firstEnrollment)->forSection($sections[1])->create();
        SectionProgress::factory()->forEnrollment($secondEnrollment)->forSection($sections[0])->create();
        SectionProgress::factory()->forEnrollment($excludedEnrollment)->forSection($sections[2])->create();
        $enrollments = new Collection([$firstEnrollment, $secondEnrollment, $emptyEnrollment]);
        $service = app(LearningProgressService::class);

        // Act
        $result = $service->batchCalculateProgress($enrollments);

        // Assert
        $this->assertSame([
            $firstEnrollment->id => 0.6667,
            $secondEnrollment->id => 0.3333,
            $emptyEnrollment->id => 0.0,
        ], $result);
        foreach ($enrollments as $enrollment) {
            $summary = $service->summarizeProgress($enrollment);
            $this->assertSame($summary->overallCompletionRatio, $result[$enrollment->id]);
        }
    }

    public function test_batch_uses_one_query_for_multiple_enrollments(): void
    {
        // Arrange
        $enrollments = Enrollment::factory()->learning()->count(3)->create();
        $service = app(LearningProgressService::class);
        DB::flushQueryLog();
        DB::enableQueryLog();

        // Act
        $result = $service->batchCalculateProgress($enrollments);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Assert
        $this->assertCount(1, $queries);
        $this->assertCount(3, $result);
    }

    public function test_chapter_counts_include_only_published_chapters_and_sections_in_the_original_order(): void
    {
        // Arrange
        $part = Part::factory()->published()->create();
        $secondChapter = Chapter::factory()->forPart($part)->published()->create(['order' => 20]);
        $firstChapter = Chapter::factory()->forPart($part)->published()->create(['order' => 10]);
        $emptyChapter = Chapter::factory()->forPart($part)->published()->create(['order' => 30]);
        $draftChapter = Chapter::factory()->forPart($part)->draft()->create(['order' => 1]);
        Section::factory()->forChapter($firstChapter)->published()->count(2)->create();
        Section::factory()->forChapter($firstChapter)->draft()->create();
        Section::factory()->forChapter($secondChapter)->published()->create();
        Section::factory()->forChapter($draftChapter)->published()->create();
        Chapter::factory()->published()->create(['order' => 1]);

        // Act
        $chapters = app(LearningProgressService::class)->chaptersWithSectionCounts($part);

        // Assert
        $this->assertInstanceOf(Collection::class, $chapters);
        $this->assertSame([$firstChapter->id, $secondChapter->id, $emptyChapter->id], $chapters->pluck('id')->all());
        $this->assertSame(2, $chapters[0]->sections_total_count);
        $this->assertSame(1, $chapters[1]->sections_total_count);
        $this->assertSame(0, $chapters[2]->sections_total_count);
    }

    public function test_chapter_counts_return_an_empty_collection_when_no_chapters_are_published(): void
    {
        // Arrange
        $part = Part::factory()->published()->create();
        Chapter::factory()->forPart($part)->draft()->create();

        // Act
        $chapters = app(LearningProgressService::class)->chaptersWithSectionCounts($part);

        // Assert
        $this->assertInstanceOf(Collection::class, $chapters);
        $this->assertTrue($chapters->isEmpty());
    }

    public function test_completed_sections_are_grouped_by_requested_chapter_and_enrollment(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $otherEnrollment = Enrollment::factory()->for($enrollment->certification)->learning()->create();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create();
        $firstChapter = Chapter::factory()->forPart($part)->published()->create();
        $secondChapter = Chapter::factory()->forPart($part)->published()->create();
        $unreadChapter = Chapter::factory()->forPart($part)->published()->create();
        $otherChapter = Chapter::factory()->forPart($part)->published()->create();
        $readSections = Section::factory()->forChapter($firstChapter)->published()->count(2)->create();
        foreach ($readSections as $section) {
            SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
        }
        $secondSection = Section::factory()->forChapter($secondChapter)->published()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($secondSection)->create();
        $draftSection = Section::factory()->forChapter($firstChapter)->draft()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($draftSection)->create();
        $unreadSection = Section::factory()->forChapter($unreadChapter)->published()->create();
        SectionProgress::factory()->forEnrollment($otherEnrollment)->forSection($unreadSection)->create();
        $otherSection = Section::factory()->forChapter($otherChapter)->published()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($otherSection)->create();
        $chapters = new Collection([$firstChapter, $secondChapter, $unreadChapter]);

        // Act
        $result = app(LearningProgressService::class)->completedSectionsByChapter($enrollment, $chapters);

        // Assert
        $this->assertCount(2, $result);
        $this->assertSame(2, $result[$firstChapter->id]);
        $this->assertSame(1, $result[$secondChapter->id]);
        $this->assertArrayNotHasKey($unreadChapter->id, $result);
        $this->assertArrayNotHasKey($otherChapter->id, $result);
    }

    public function test_completed_sections_return_an_empty_array_without_an_enrollment(): void
    {
        // Arrange
        $chapter = Chapter::factory()->published()->create();
        $section = Section::factory()->forChapter($chapter)->published()->create();
        SectionProgress::factory()->forSection($section)->create();
        $chapters = new Collection([$chapter]);

        // Act
        $result = app(LearningProgressService::class)->completedSectionsByChapter(null, $chapters);

        // Assert
        $this->assertSame([], $result);
    }

    public function test_completed_sections_return_an_empty_array_without_chapters(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $section = Section::factory()->published()->create();
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
        $chapters = new Collection;

        // Act
        $result = app(LearningProgressService::class)->completedSectionsByChapter($enrollment, $chapters);

        // Assert
        $this->assertSame([], $result);
    }
}
