<?php

namespace App\Http\Controllers;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\GradeChange;
use App\Services\AcademicRecord;
use App\Services\GradeScale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Every action answers JSON to API clients and HTML (a page or a redirect) to the browser.
 */
class GradeController extends Controller
{
    public function __construct(
        private GradeScale $gradeScale,
        private AcademicRecord $academicRecord,
    ) {}

    /**
     * The section's lecturer enters (or corrects) the score of one enrollment.
     */
    public function update(Request $request, Enrollment $enrollment): JsonResponse|RedirectResponse
    {
        Gate::authorize('grade', $enrollment);

        $validated = $request->validate([
            'score' => ['required', 'numeric', 'between:0,100'],
        ]);

        // The database keeps 2 decimals, so round first: the letter must match the stored score (TC02-34).
        $score = round((float) $validated['score'], 2);
        $result = $this->gradeScale->convert($score);

        $grade = DB::transaction(function () use ($enrollment, $score, $result, $request): ?Grade {
            // Lock the enrollment and read its status again: a drop that lands between the
            // check and the save must not end up with a grade saved after it (TC02-38).
            $lockedEnrollment = Enrollment::query()->lockForUpdate()->findOrFail($enrollment->id);

            if ($lockedEnrollment->status === EnrollmentStatus::Dropped) {
                return null;
            }

            $previousGrade = Grade::query()->where('enrollment_id', $enrollment->id)->first();

            $grade = Grade::query()->updateOrCreate(
                ['enrollment_id' => $enrollment->id],
                [
                    'score' => $score,
                    'letter' => $result->letter,
                    'grade_point' => $result->gradePoint,
                    'graded_by' => $request->user()->id,
                    'graded_at' => now(),
                ],
            );

            // Who changed what, from what: a correction no longer erases the old value (TC02-42).
            GradeChange::query()->create([
                'enrollment_id' => $enrollment->id,
                'changed_by' => $request->user()->id,
                'old_score' => $previousGrade?->score,
                'old_letter' => $previousGrade?->letter,
                'new_score' => $score,
                'new_letter' => $result->letter,
                'changed_at' => now(),
            ]);

            return $grade;
        });

        if ($grade === null) {
            $message = 'A dropped enrollment cannot be graded.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        return $request->expectsJson()
            ? response()->json(['data' => $grade])
            : back()->with('status', "Saved {$enrollment->student->name}'s grade: {$grade->letter}.");
    }

    /**
     * The logged-in student's own grades (KHS) and cumulative GPA.
     */
    public function index(Request $request): JsonResponse|View
    {
        $student = $request->user();

        $grades = Grade::query()
            ->whereHas('enrollment', fn ($query) => $query
                ->where('student_id', $student->id)
                ->where('status', EnrollmentStatus::Enrolled))
            ->with('enrollment.section.course', 'enrollment.section.semester')
            ->get();

        $gpa = $this->academicRecord->gpaFor($student);

        if ($request->expectsJson()) {
            return response()->json(['data' => $grades, 'gpa' => $gpa]);
        }

        return view('grades.index', [
            'gradesBySemester' => $grades
                ->sortByDesc(fn (Grade $grade) => $grade->enrollment->section->semester->start_date)
                ->groupBy(fn (Grade $grade): string => $grade->enrollment->section->semester->name),
            'gpa' => $gpa,
            'creditLimit' => $this->academicRecord->creditLimitFor($student),
        ]);
    }
}
