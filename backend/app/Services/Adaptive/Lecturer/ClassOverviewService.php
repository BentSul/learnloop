<?php

namespace App\Services\Adaptive\Lecturer;

use App\Models\Attempt;
use App\Models\CanvasConnection;
use App\Models\Course;
use App\Models\LearnerTopicGoal;
use App\Models\SyncRun;
use App\Models\User;
use App\Services\Adaptive\Canvas\CanvasGateway;
use App\Services\Adaptive\CourseAccess;
use App\Services\Adaptive\TopicPerformanceService;

/**
 * Lecturer view of a course: how the class is doing per topic, and one learner's detail
 * (spec §13.2 learner summaries, §15.4). Learners are the course's Canvas students who have
 * connected LearnLoop. Uses stored evidence; it does not trigger Canvas syncs.
 */
final class ClassOverviewService
{
    private const STATUSES = ['needs_help', 'getting_there', 'strong_unconfirmed', 'strong', 'not_enough_evidence'];

    public function __construct(
        private readonly CanvasGateway $gateway,
        private readonly CourseAccess $access,
        private readonly TopicPerformanceService $performance = new TopicPerformanceService(),
    ) {
    }

    /** @return array{topics: list<array<string, mixed>>, learners: list<array<string, mixed>>} */
    public function forCourse(User $lecturer, Course $course): array
    {
        $learners = $this->learners($lecturer, $course);

        $topics = [];
        $rows = [];
        foreach ($learners as $learner) {
            $results = $this->performance->forLearnerCourse($learner, $course);
            $cells = [];
            foreach ($results as $r) {
                $topics[$r['topic_id']] ??= ['topic_id' => $r['topic_id'], 'topic_name' => $r['topic_name'], 'counts' => array_fill_keys(self::STATUSES, 0)];
                $topics[$r['topic_id']]['counts'][$r['status']]++;
                $cells[] = [
                    'topic_id' => $r['topic_id'],
                    'status' => $r['status'],
                    'performance_display' => $r['performance_display'],
                    'confidence' => $r['confidence'],
                    'conflict' => $r['conflict'] !== null,
                    'pending_count' => $r['pending_count'],
                ];
            }
            $rows[] = ['learner' => ['id' => $learner->id, 'name' => $learner->name], 'topics' => $cells];
        }

        if ($topics === []) {
            foreach ($course->topics()->where('status', 'active')->orderBy('id')->get() as $topic) {
                $topics[$topic->id] = ['topic_id' => $topic->id, 'topic_name' => $topic->name, 'counts' => array_fill_keys(self::STATUSES, 0)];
            }
        }

        return ['topics' => array_values($topics), 'learners' => $rows];
    }

    /** One learner's full topic results, for a lecturer of the course (404 otherwise). */
    public function learnerDetail(User $lecturer, Course $course, int $learnerId): array
    {
        $learner = collect($this->learners($lecturer, $course))->firstWhere('id', $learnerId);
        if ($learner === null) {
            throw LecturerException::notFound();
        }

        return [
            'learner' => ['id' => $learner->id, 'name' => $learner->name],
            'topics' => $this->performance->forLearnerCourse($learner, $course),
        ];
    }

    /** @return list<User> */
    private function learners(User $lecturer, Course $course): array
    {
        if (! $this->access->isLecturer($lecturer, $course)) {
            throw LecturerException::notFound();
        }

        $userIds = collect();

        $canvasCourseId = $course->canvasLink?->canvas_course_id;
        $connection = CanvasConnection::where('user_id', $lecturer->id)->whereNull('revoked_at')->first();
        if ($canvasCourseId !== null && $connection !== null) {
            $canvasIds = $this->gateway->courseStudents($canvasCourseId, $connection->canvas_user_id);
            if ($canvasIds !== []) {
                $userIds = $userIds->merge(
                    CanvasConnection::whereIn('canvas_user_id', $canvasIds)
                        ->whereNull('revoked_at')
                        ->pluck('user_id')
                );
            }
        }

        // Also include learners who have course activity (Canvas syncs, quiz attempts, or topic goals/help
        // requests) and token-connected students enrolled in this Canvas course, so lecturer/admin accounts
        // without a Canvas teacher token still see every student's performance.
        $userIds = $userIds
            ->merge(SyncRun::where('course_id', $course->id)->where('status', 'succeeded')->pluck('user_id'))
            ->merge(
                Attempt::whereHas('assessment', fn ($q) => $q->where('course_id', $course->id))
                    ->pluck('learner_id')
            )
            ->merge(
                LearnerTopicGoal::whereHas('topic', fn ($q) => $q->where('course_id', $course->id))
                    ->pluck('learner_id')
            );

        if ($canvasCourseId !== null) {
            $tokenConnections = CanvasConnection::with('user')
                ->where('adapter', 'token')
                ->whereNull('revoked_at')
                ->get();

            foreach ($tokenConnections as $conn) {
                if ($conn->user !== null && $this->access->isStudent($conn->user, $course)) {
                    $userIds->push($conn->user_id);
                }
            }
        }

        return User::whereIn('id', $userIds->unique()->values()->all())
            ->orderBy('name')
            ->get()
            ->all();
    }
}
