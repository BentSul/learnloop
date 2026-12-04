<?php

namespace App\Services\Adaptive\Canvas;

use App\Models\Assessment;
use App\Models\AssessmentItem;
use App\Models\CanvasConnection;
use App\Models\Course;
use App\Models\CourseLink;
use App\Models\Question;
use App\Models\Topic;
use App\Models\TopicResource;
use App\Models\User;
use App\Services\Adaptive\Lecturer\LecturerException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Lecturers add their own Canvas courses to LearnLoop from the website (instead of an admin
 * running learnloop:link-course). A lecturer can add only courses they teach in Canvas;
 * an admin can add any course by its Canvas ID.
 */
class CourseLinkService
{
    public function __construct(private readonly CanvasGateway $gateway)
    {
    }

    /**
     * Canvas courses the user teaches, each marked with its LearnLoop course if already added.
     *
     * @return list<array{canvas_course_id: string, name: string, course_code: string, learnloop_course_id: int|null}>
     */
    public function teachingCourses(User $user): array
    {
        $canvasUserId = $this->connection($user)->canvas_user_id;
        $courses = $this->gateway->teachingCourses($canvasUserId);
        $linked = CourseLink::whereIn('canvas_course_id', array_column($courses, 'id'))
            ->pluck('course_id', 'canvas_course_id');

        return array_map(fn (array $c) => [
            'canvas_course_id' => $c['id'],
            'name' => $c['name'],
            'course_code' => $c['course_code'],
            'learnloop_course_id' => $linked[$c['id']] ?? null,
        ], $courses);
    }

    /**
     * @param  array{name?: string|null, code?: string|null}  $override  admin only, when Canvas details cannot be read
     * @return array{id: int, name: string, code: string|null, canvas_course_id: string}
     */
    public function link(User $user, string $canvasCourseId, array $override = []): array
    {
        $canvasCourseId = trim($canvasCourseId);
        if (! ctype_digit($canvasCourseId)) {
            throw LecturerException::invalid('The Canvas course ID is the number in the course address, e.g. 12345 in /courses/12345.');
        }
        if (CourseLink::where('canvas_course_id', $canvasCourseId)->exists()) {
            throw LecturerException::conflict('This Canvas course is already in LearnLoop.');
        }

        $isAdmin = $user->role === 'admin';
        $connection = CanvasConnection::where('user_id', $user->id)->whereNull('revoked_at')->first();
        $details = null;

        if ($connection !== null) {
            $role = $this->gateway->courseRole($canvasCourseId, $connection->canvas_user_id);
            if ($role !== 'teacher' && ! $isAdmin) {
                throw LecturerException::invalid('You can only add Canvas courses you teach.');
            }
            $details = $role === null ? null : $this->gateway->course($canvasCourseId, $connection->canvas_user_id);
        } elseif (! $isAdmin) {
            throw new CanvasNotConnected('Connect your Canvas account first.');
        }

        $name = trim((string) ($details['name'] ?? ($isAdmin ? ($override['name'] ?? '') : '')));
        $code = trim((string) ($details['course_code'] ?? ($isAdmin ? ($override['code'] ?? '') : '')));
        if ($name === '') {
            throw LecturerException::invalid('LearnLoop could not read this course from Canvas. Give it a name.');
        }

        $code = self::uniqueCode($code, $canvasCourseId);

        try {
            $course = DB::transaction(function () use ($name, $code, $canvasCourseId) {
                $course = Course::create(['name' => mb_substr($name, 0, 255), 'code' => $code]);
                CourseLink::create(['course_id' => $course->id, 'canvas_course_id' => $canvasCourseId]);

                return $course;
            });
        } catch (UniqueConstraintViolationException) {
            throw LecturerException::conflict('This Canvas course is already in LearnLoop.');
        }

        return ['id' => $course->id, 'name' => $course->name, 'code' => $course->code, 'canvas_course_id' => $canvasCourseId];
    }

    /** Course codes are unique in LearnLoop; when one is taken (e.g. by a demo course), add the Canvas ID. */
    public static function uniqueCode(?string $code, string $canvasCourseId): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }
        $code = mb_substr($code, 0, 50);
        if (! Course::where('code', $code)->exists()) {
            return $code;
        }

        return mb_substr($code, 0, 49 - strlen($canvasCourseId)).'-'.$canvasCourseId;
    }

    /**
     * Auto-discovers and links any active Canvas courses (different sections or entirely
     * different courses) that a token-connected user is enrolled in. If another section of
     * the same course code already has topics/questions in LearnLoop, clones them so the
     * new section has study material and practice quizzes ready immediately.
     */
    public static function discoverCoursesForUser(User $user, bool $force = false): void
    {
        if (! in_array(config('adaptive.canvas.adapter'), ['token', 'hybrid'], true)) {
            return;
        }

        $connection = CanvasConnection::where('user_id', $user->id)
            ->where('adapter', 'token')
            ->whereNull('revoked_at')
            ->first();

        if ($connection === null) {
            return;
        }

        try {
            $token = app(CanvasOAuthService::class)->freshToken($connection);
        } catch (Throwable) {
            return;
        }

        $cacheKey = 'canvas-autodiscover:'.hash('sha256', $user->id.'|'.$token);
        if (! $force && Cache::has($cacheKey)) {
            return;
        }

        try {
            $canvasCourses = app(CanvasClient::class)->getList(
                $token,
                '/api/v1/courses',
                ['enrollment_state' => 'active']
            );
        } catch (Throwable) {
            return;
        }

        Cache::put($cacheKey, true, now()->addMinutes((int) config('adaptive.canvas.role_cache_minutes', 10)));

        foreach ($canvasCourses as $raw) {
            $canvasCourseId = trim((string) ($raw['id'] ?? ''));
            if ($canvasCourseId === '' || ! ctype_digit($canvasCourseId) || ! empty($raw['access_restricted_by_date'])) {
                continue;
            }

            if (CourseLink::where('canvas_course_id', $canvasCourseId)->exists()) {
                continue;
            }

            [$cleanName, $cleanCode, $basePrefix] = self::cleanCanvasCourseMeta(
                (string) ($raw['name'] ?? ''),
                (string) ($raw['course_code'] ?? ''),
                $canvasCourseId
            );

            if ($cleanName === '') {
                continue;
            }

            try {
                $createdCourse = DB::transaction(function () use ($cleanName, $cleanCode, $canvasCourseId) {
                    $code = self::uniqueCode($cleanCode, $canvasCourseId);
                    $course = Course::create(['name' => mb_substr($cleanName, 0, 255), 'code' => $code]);
                    CourseLink::create(['course_id' => $course->id, 'canvas_course_id' => $canvasCourseId]);

                    return $course;
                });

                if ($basePrefix !== null) {
                    self::cloneContentFromSiblingSection($createdCourse, $basePrefix, $user->id);
                }
            } catch (UniqueConstraintViolationException) {
                // Concurrent request linked the same Canvas course.
            }
        }
    }

    /**
     * Strips semester prefixes like "[26-27_SEM1_CS222_A] - Data Structures" into
     * ["Data Structures", "CS222-A", "CS222"].
     *
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    public static function cleanCanvasCourseMeta(string $rawName, string $rawCode, string $canvasCourseId): array
    {
        $name = trim($rawName);
        if (preg_match('/^\[[^\]]+\]\s*[-–—:]\s*(.+)$/u', $name, $m)) {
            $name = trim($m[1]);
        }

        $codeSource = trim($rawCode) !== '' ? trim($rawCode) : trim($rawName);
        $basePrefix = null;
        $shortCode = $codeSource !== '' ? $codeSource : null;

        if (preg_match('/([A-Z]{2,6}\d{3})(?:[_\-\s]+([A-Z0-9]{1,4}))?/i', $codeSource, $cm)) {
            $basePrefix = strtoupper($cm[1]);
            $section = isset($cm[2]) && $cm[2] !== '' ? strtoupper($cm[2]) : null;
            $shortCode = $section !== null ? "{$basePrefix}-{$section}" : $basePrefix;
        }

        return [$name, $shortCode, $basePrefix];
    }

    private static function cloneContentFromSiblingSection(Course $target, string $basePrefix, int $creatorId): void
    {
        $template = Course::where('id', '!=', $target->id)
            ->where(function ($q) use ($basePrefix) {
                $q->where('code', $basePrefix)
                    ->orWhere('code', 'like', $basePrefix.'-%');
            })
            ->whereHas('topics')
            ->orderBy('id')
            ->first();

        if ($template === null) {
            return;
        }

        $topics = $template->topics()
            ->where('status', 'active')
            ->with(['publishedResources', 'questions' => fn ($q) => $q->where('status', 'active')->orderBy('id')])
            ->orderBy('id')
            ->get();

        foreach ($topics as $srcTopic) {
            $newTopic = Topic::create([
                'course_id' => $target->id,
                'name' => $srcTopic->name,
                'description' => $srcTopic->description,
                'learning_outcomes' => $srcTopic->learning_outcomes,
                'status' => 'active',
            ]);

            foreach ($srcTopic->publishedResources as $pos => $res) {
                TopicResource::create([
                    'topic_id' => $newTopic->id,
                    'kind' => $res->kind,
                    'title' => $res->title,
                    'url' => $res->url,
                    'note' => $res->note,
                    'status' => 'published',
                    'source' => $res->source,
                    'position' => $pos + 1,
                    'added_by' => $creatorId,
                ]);
            }

            if ($srcTopic->questions->isNotEmpty()) {
                $practice = Assessment::create([
                    'course_id' => $target->id,
                    'topic_id' => $newTopic->id,
                    'assessment_type' => 'practice',
                    'title' => "{$newTopic->name} practice",
                    'status' => 'open',
                    'created_by' => $creatorId,
                ]);

                foreach ($srcTopic->questions as $qPos => $srcQ) {
                    $newQ = Question::create([
                        'topic_id' => $newTopic->id,
                        'question_type' => $srcQ->question_type,
                        'question_text' => $srcQ->question_text,
                        'difficulty' => $srcQ->difficulty,
                        'max_marks' => $srcQ->max_marks,
                        'answer_data' => $srcQ->answer_data,
                        'explanation' => $srcQ->explanation,
                        'source' => $srcQ->source,
                        'status' => 'active',
                        'created_by' => $creatorId,
                    ]);

                    AssessmentItem::create([
                        'assessment_id' => $practice->id,
                        'question_id' => $newQ->id,
                        'position' => $qPos + 1,
                    ]);
                }
            }
        }
    }

    private function connection(User $user): CanvasConnection
    {
        return CanvasConnection::where('user_id', $user->id)->whereNull('revoked_at')->first()
            ?? throw new CanvasNotConnected('Connect your Canvas account first.');
    }
}
