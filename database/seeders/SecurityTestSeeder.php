<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Models\CourseSection;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\SectionSchedule;
use App\Models\Semester;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * The test data of the security test cases TC01, TC02 and TC03
 * (system-specification/test-case/*.md). Every password is "password".
 *
 * build() is shared by the Pest tests (tests/Feature/Security) and by the stack
 * scripts (tests/Stack), so both always talk about the same Student A, S1, E1...
 *
 * Course codes are zero-padded (SEC-S01, not SEC-S1) so that one code is never
 * a substring of another, which keeps assertSee() / assertDontSee() honest.
 *
 * Student A's grades: G1 = 80 (AB, 3.50) and G3 = 30 (E, 0.00), both 3 SKS,
 * so A's GPA is 1.75 and A's credit limit is 18 SKS.
 */
class SecurityTestSeeder extends Seeder
{
    /**
     * Number of extra students (race-01@security.test ...) for the race tests.
     */
    public const int RACE_STUDENTS = 10;

    /**
     * Where the stack scripts read the IDs from (storage/app/private/...).
     */
    public const string IDS_FILE = 'security-fixture.json';

    public function run(): void
    {
        $fixture = self::build();

        for ($number = 1; $number <= self::RACE_STUDENTS; $number++) {
            $fixture[sprintf('R%02d', $number)] = User::factory()->create([
                'name' => sprintf('Race Student %02d', $number),
                'email' => sprintf('race-%02d@security.test', $number),
            ]);
        }

        Storage::put(self::IDS_FILE, json_encode(
            array_map(fn (Model $model): int => $model->getKey(), $fixture),
            JSON_PRETTY_PRINT,
        ));
    }

    /**
     * @return array<string, Model>
     */
    public static function build(): array
    {
        $now = Semester::factory()->active()->create([
            'code' => '2026-1', 'name' => 'Semester Now', 'start_date' => '2026-09-01', 'end_date' => '2027-01-31',
        ]);
        $past = Semester::factory()->create([
            'code' => '2025-2', 'name' => 'Semester Past', 'start_date' => '2026-02-01', 'end_date' => '2026-06-30',
        ]);

        $studentA = self::student('Student A', 'student-a@security.test', '2026000001');
        $studentB = self::student('Student B', 'student-b@security.test', '2026000002');
        $studentC = self::student('Student C', 'student-c@security.test', '2026000003');
        $lecturer1 = User::factory()->lecturer()->create(['name' => 'Lecturer L1', 'email' => 'lecturer-1@security.test']);
        $lecturer2 = User::factory()->lecturer()->create(['name' => 'Lecturer L2', 'email' => 'lecturer-2@security.test']);
        $admin = User::factory()->admin()->create(['name' => 'Admin', 'email' => 'admin@security.test']);

        $sameCourse = Course::factory()->create(['code' => 'SEC-S78', 'name' => 'Same Course']);

        // [semester, lecturer, course code or course, credits, capacity, section code, meetings (day, start, end)]
        $sections = [
            'S1' => [$now, $lecturer1, 'SEC-S01', 3, 30, 'A', [[1, '08:00', '10:30']]],
            'S2' => [$now, $lecturer2, 'SEC-S02', 3, 40, 'A', [[2, '08:00', '10:30']]],
            'S3' => [$now, $lecturer2, 'SEC-S03', 3, 40, 'A', [[3, '08:00', '10:30']]],
            'S4' => [$now, $lecturer2, 'SEC-S04', 3, 1, 'A', [[4, '08:00', '10:30']]],
            'S5' => [$now, $lecturer2, 'SEC-S05', 3, 40, 'A', [[1, '13:00', '15:30']]],
            'S6' => [$now, $lecturer2, 'SEC-S06', 3, 40, 'A', [[1, '13:00', '15:30']]],
            'S7' => [$now, $lecturer2, $sameCourse, 3, 40, 'A', [[2, '13:00', '15:30']]],
            'S8' => [$now, $lecturer2, $sameCourse, 3, 40, 'B', [[3, '13:00', '15:30']]],
            'S9' => [$now, $lecturer2, 'SEC-S09', 8, 40, 'A', [[4, '13:00', '15:30']]],
            'S10' => [$now, $lecturer2, 'SEC-S10', 8, 40, 'A', [[5, '13:00', '15:30']]],
            'S11' => [$now, $lecturer2, 'SEC-S11', 3, 40, 'A', [[5, '08:00', '10:30']]],
            'P1' => [$past, $lecturer1, 'SEC-P01', 3, 40, 'A', [[1, '08:00', '10:30']]],
        ];

        $fixture = [
            'Now' => $now, 'Past' => $past,
            'A' => $studentA, 'B' => $studentB, 'C' => $studentC,
            'L1' => $lecturer1, 'L2' => $lecturer2, 'Admin' => $admin,
            'SameCourse' => $sameCourse,
        ];

        foreach ($sections as $name => [$semester, $lecturer, $course, $credits, $capacity, $sectionCode, $meetings]) {
            $fixture[$name] = self::section($semester, $lecturer, $course, $credits, $capacity, $sectionCode, $meetings);
        }

        $fixture['E1'] = self::enrollment($studentA, $fixture['S1']);
        $fixture['G1'] = self::grade($fixture['E1'], 80, $lecturer1);
        $fixture['E2'] = self::enrollment($studentB, $fixture['S2']);
        $fixture['G2'] = self::grade($fixture['E2'], 90, $lecturer2);
        $fixture['E3'] = self::enrollment($studentA, $fixture['P1']);
        $fixture['G3'] = self::grade($fixture['E3'], 30, $lecturer1);

        return $fixture;
    }

    private static function student(string $name, string $email, string $nim): User
    {
        return User::factory()->create(['name' => $name, 'email' => $email, 'nim' => $nim]);
    }

    /**
     * @param  list<array{int, string, string}>  $meetings
     */
    private static function section(Semester $semester, User $lecturer, Course|string $course, int $credits, int $capacity, string $sectionCode, array $meetings): CourseSection
    {
        $course = $course instanceof Course
            ? $course
            : Course::factory()->create(['code' => $course, 'name' => "Course {$course}", 'credits' => $credits]);

        $section = CourseSection::factory()->create([
            'course_id' => $course->id,
            'semester_id' => $semester->id,
            'lecturer_id' => $lecturer->id,
            'section_code' => $sectionCode,
            'capacity' => $capacity,
        ]);

        foreach ($meetings as [$day, $start, $end]) {
            SectionSchedule::factory()->at($day, $start, $end)->create(['course_section_id' => $section->id]);
        }

        return $section;
    }

    private static function enrollment(User $student, CourseSection $section): Enrollment
    {
        return Enrollment::factory()->create(['student_id' => $student->id, 'course_section_id' => $section->id]);
    }

    private static function grade(Enrollment $enrollment, float $score, User $lecturer): Grade
    {
        return Grade::factory()->score($score)->create(['enrollment_id' => $enrollment->id, 'graded_by' => $lecturer->id]);
    }
}
