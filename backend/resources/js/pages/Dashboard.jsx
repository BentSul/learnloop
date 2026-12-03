import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
    acceptRecommendation,
    dismissRecommendation,
    fetchCourseTopics,
    fetchMyCourses,
    fetchMyGoals,
    fetchRecommendationShortlist,
    postponeRecommendation,
    removeHelpRequest,
    removeMasteryGoal,
    startRevisionQuiz,
} from '../api/adaptive';
import { parseApiError } from '../api/client';
import { useAuth } from '../auth/AuthContext';
import PostponeModal from '../components/PostponeModal';
import RecommendationCard from '../components/RecommendationCard';

export default function Dashboard() {
    const {
        user,
        canAccessLecturerTools,
        isCanvasTeacher,
        teachingCourses,
        teachingCourseIds,
    } = useAuth();
    const navigate = useNavigate();

    const [courses, setCourses] = useState([]);
    const [shortlist, setShortlist] = useState([]);
    const [goals, setGoals] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [busyId, setBusyId] = useState(null);
    const [postponeTarget, setPostponeTarget] = useState(null);

    const isLecturerOnly = user?.role === 'lecturer';
    const isAdmin = user?.role === 'admin';
    const hasStudentCourses =
        !isLecturerOnly &&
        (isAdmin ||
            !isCanvasTeacher ||
            courses.some((course) => !teachingCourseIds.includes(Number(course.id))));

    const loadDashboard = useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const [coursesRes, shortlistRes, goalsRes] = await Promise.all([
                fetchMyCourses(),
                fetchRecommendationShortlist(),
                fetchMyGoals(),
            ]);
            const courseList = Array.isArray(coursesRes) ? coursesRes : coursesRes?.data ?? [];
            setCourses(courseList);
            setShortlist(shortlistRes?.data ?? []);
            setGoals(Array.isArray(goalsRes) ? goalsRes : goalsRes?.data ?? []);

            // Trigger the backend's 15-minute smart sync check per course in the background
            // so newly posted Canvas grades refresh recommendations automatically.
            if (user?.role !== 'lecturer' && courseList.length > 0) {
                Promise.allSettled(
                    courseList.map((course) => fetchCourseTopics(course.id)),
                ).then(async (settled) => {
                    if (settled.some((r) => r.status === 'fulfilled')) {
                        try {
                            const refreshed = await fetchRecommendationShortlist();
                            setShortlist(refreshed?.data ?? []);
                        } catch {
                            // Keep initial shortlist on transient error.
                        }
                    }
                });
            }
        } catch (err) {
            setError(parseApiError(err).message);
        } finally {
            setLoading(false);
        }
    }, [user?.role]);

    useEffect(() => {
        loadDashboard();
    }, [loadDashboard]);

    const handleAccept = async (id) => {
        setBusyId(id);
        setError(null);
        try {
            await acceptRecommendation(id);
            await loadDashboard();
        } catch (err) {
            setError(parseApiError(err).message);
        } finally {
            setBusyId(null);
        }
    };

    const handlePostponeConfirm = async (id, isoReminder) => {
        setBusyId(id);
        setError(null);
        try {
            await postponeRecommendation(id, isoReminder);
            setPostponeTarget(null);
            await loadDashboard();
        } catch (err) {
            setError(parseApiError(err).message);
        } finally {
            setBusyId(null);
        }
    };

    const handleDismiss = async (id) => {
        setBusyId(id);
        setError(null);
        try {
            await dismissRecommendation(id);
            await loadDashboard();
        } catch (err) {
            setError(parseApiError(err).message);
        } finally {
            setBusyId(null);
        }
    };

    const handleStartRevision = async (topicId) => {
        setError(null);
        try {
            const attempt = await startRevisionQuiz(topicId);
            navigate(`/attempts/${attempt.attempt_id}`, { state: { attempt } });
        } catch (err) {
            setError(parseApiError(err).message);
        }
    };

    const handleRemoveGoalItem = async (goal) => {
        setError(null);
        try {
            if (goal.goal_type === 'help') {
                await removeHelpRequest(goal.topic.id);
            } else {
                await removeMasteryGoal(goal.topic.id);
            }
            await loadDashboard();
        } catch (err) {
            setError(parseApiError(err).message);
        }
    };

    return (
        <div className="space-y-8">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900">Welcome, {user.name}</h1>
                    <p className="mt-1 text-sm text-slate-600">
                        Track your per-topic performance, confidence, and personalized study recommendations.
                    </p>
                </div>
                {canAccessLecturerTools && (
                    <Link
                        to="/lecturer"
                        className="rounded-md bg-indigo-700 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-800"
                    >
                        Open Lecturer Tools
                    </Link>
                )}
            </div>

            {error && (
                <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                    {error}
                </div>
            )}

            {/* Courses Section */}
            <section>
                <div className="mb-3 flex items-center justify-between">
                    <h2 className="text-lg font-semibold text-slate-900">Your Courses</h2>
                </div>

                {loading ? (
                    <div className="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-500">
                        Loading your courses…
                    </div>
                ) : courses.length === 0 ? (
                    <div className="rounded-xl border border-dashed border-slate-300 bg-white p-6 text-sm text-slate-600">
                        {isCanvasTeacher ? (
                            <p>
                                You teach {teachingCourses.length} course
                                {teachingCourses.length === 1 ? '' : 's'} in Canvas.{' '}
                                <Link
                                    to="/lecturer"
                                    className="font-semibold text-indigo-700 underline hover:text-indigo-900"
                                >
                                    Open Lecturer Tools to add your course to LearnLoop →
                                </Link>
                            </p>
                        ) : (
                            <p>
                                No Canvas-linked courses found for your account yet.{' '}
                                <Link
                                    to="/canvas"
                                    className="font-semibold text-indigo-700 underline hover:text-indigo-900"
                                >
                                    Check your Canvas connection →
                                </Link>
                            </p>
                        )}
                    </div>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2">
                        {courses.map((course) => {
                            const teachesInCanvas = teachingCourseIds.includes(Number(course.id));
                            const teachesThisCourse =
                                isLecturerOnly || isAdmin || teachesInCanvas;
                            const studiesThisCourse =
                                !isLecturerOnly && !teachesInCanvas;

                            return (
                                <div
                                    key={course.id}
                                    className="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-indigo-300"
                                >
                                    <div>
                                        <span className="inline-block rounded-md bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold text-indigo-700">
                                            {course.code}
                                        </span>
                                        <h3 className="mt-2 text-lg font-semibold text-slate-900">
                                            {course.name}
                                        </h3>
                                    </div>
                                    <div className="mt-4 flex flex-wrap items-center gap-2 pt-2">
                                        {studiesThisCourse && (
                                            <Link
                                                to={`/courses/${course.id}`}
                                                className="rounded-md bg-indigo-700 px-3.5 py-1.5 text-xs font-medium text-white hover:bg-indigo-800"
                                            >
                                                View topics & practice
                                            </Link>
                                        )}
                                        {teachesThisCourse && (
                                            <Link
                                                to={`/lecturer/courses/${course.id}`}
                                                className={
                                                    studiesThisCourse
                                                        ? 'rounded-md border border-slate-300 px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50'
                                                        : 'rounded-md bg-indigo-700 px-3.5 py-1.5 text-xs font-medium text-white hover:bg-indigo-800'
                                                }
                                            >
                                                Manage course (Lecturer Tools)
                                            </Link>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </section>

            {/* Active Goals & Help Requests */}
            {goals.length > 0 && (
                <section>
                    <h2 className="mb-3 text-lg font-semibold text-slate-900">
                        Active Mastery Goals & Help Requests
                    </h2>
                    <div className="flex flex-wrap gap-2">
                        {goals.map((g) => (
                            <div
                                key={g.id}
                                className={`inline-flex items-center gap-2 rounded-full border px-3 py-1 text-xs font-medium ${
                                    g.goal_type === 'help'
                                        ? 'border-rose-200 bg-rose-50 text-rose-800'
                                        : 'border-indigo-200 bg-indigo-50 text-indigo-800'
                                }`}
                            >
                                <span>
                                    {g.goal_type === 'help' ? 'Help requested:' : 'Mastery goal:'}{' '}
                                    <strong>{g.topic?.name}</strong>
                                </span>
                                <button
                                    type="button"
                                    onClick={() => handleRemoveGoalItem(g)}
                                    title="Remove"
                                    aria-label={`Remove ${g.goal_type === 'help' ? 'help request' : 'mastery goal'} for ${g.topic?.name ?? 'topic'}`}
                                    className="ml-1 rounded-full px-1 hover:bg-black/10"
                                >
                                    ×
                                </button>
                            </div>
                        ))}
                    </div>
                </section>
            )}

            {/* Top 5 Active Recommendations Shortlist (learners) */}
            {hasStudentCourses && (
                <section>
                    <div className="mb-3 flex items-center justify-between">
                        <div>
                            <h2 className="text-lg font-semibold text-slate-900">
                                Recommended Next Steps (Top 5)
                            </h2>
                            <p className="text-xs text-slate-500">
                                Ordered by priority, help requests, mastery goals, and lowest performance first.
                            </p>
                        </div>
                        <Link
                            to="/recommendations"
                            className="text-sm font-medium text-indigo-600 hover:underline"
                        >
                            View all recommendations →
                        </Link>
                    </div>

                    {loading ? (
                        <div className="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-500">
                            Loading recommendations…
                        </div>
                    ) : shortlist.length === 0 ? (
                        <div className="rounded-xl border border-dashed border-slate-300 bg-white p-6 text-sm text-slate-600">
                            You have no active recommendations right now. Keep up the strong work!
                        </div>
                    ) : (
                        <div className="space-y-3">
                            {shortlist.map((rec) => (
                                <RecommendationCard
                                    key={rec.id}
                                    rec={rec}
                                    busyId={busyId}
                                    onAccept={handleAccept}
                                    onOpenPostpone={setPostponeTarget}
                                    onDismiss={handleDismiss}
                                    onStartRevisionQuiz={handleStartRevision}
                                />
                            ))}
                        </div>
                    )}
                </section>
            )}

            <PostponeModal
                recommendation={postponeTarget}
                onClose={() => setPostponeTarget(null)}
                onConfirm={handlePostponeConfirm}
                submitting={busyId !== null}
            />
        </div>
    );
}
