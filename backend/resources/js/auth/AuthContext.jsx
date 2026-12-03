import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { fetchTeachingCanvasCourses } from '../api/adaptive';
import * as authApi from '../api/auth';
import { tokenStore, UNAUTHENTICATED_EVENT } from '../api/client';

const AuthContext = createContext(null);

export function AuthProvider({ children }) {
    const [user, setUser] = useState(null);
    const [teachingCourses, setTeachingCourses] = useState([]);
    // Only "loading" if there is a stored token we still have to validate.
    const [loading, setLoading] = useState(() => Boolean(tokenStore.get()));

    const refreshTeachingCourses = useCallback(async () => {
        if (!tokenStore.get()) {
            setTeachingCourses([]);
            return [];
        }
        try {
            const res = await fetchTeachingCanvasCourses();
            const list = res?.data ?? (Array.isArray(res) ? res : []);
            setTeachingCourses(list);
            return list;
        } catch {
            // 409 when Canvas is not connected yet, or 502 if Canvas is unreachable.
            setTeachingCourses([]);
            return [];
        }
    }, []);

    useEffect(() => {
        if (!tokenStore.get()) return;
        authApi
            .fetchMe()
            .then(setUser)
            .catch(() => tokenStore.clear())
            .finally(() => setLoading(false));
    }, []);

    useEffect(() => {
        if (!user) {
            setTeachingCourses([]);
            return;
        }
        refreshTeachingCourses();
    }, [user, refreshTeachingCourses]);

    useEffect(() => {
        const onUnauthenticated = () => {
            setUser(null);
            setTeachingCourses([]);
        };
        window.addEventListener(UNAUTHENTICATED_EVENT, onUnauthenticated);
        return () => window.removeEventListener(UNAUTHENTICATED_EVENT, onUnauthenticated);
    }, []);

    const signIn = useCallback(({ token, user: nextUser }) => {
        tokenStore.set(token);
        setUser(nextUser);
    }, []);

    const login = useCallback(
        async (email, password) => signIn(await authApi.login(email, password)),
        [signIn],
    );

    const register = useCallback(
        async (fields) => signIn(await authApi.register(fields)),
        [signIn],
    );

    const completeTokenSignIn = useCallback(async (token) => {
        tokenStore.set(token);
        const me = await authApi.fetchMe();
        setUser(me);
        return me;
    }, []);

    const logout = useCallback(async () => {
        try {
            await authApi.logout();
        } catch {
            // Token may already be invalid; sign out locally regardless.
        }
        tokenStore.clear();
        setUser(null);
        setTeachingCourses([]);
    }, []);

    const teachingCourseIds = useMemo(
        () =>
            teachingCourses
                .map((c) => c.learnloop_course_id)
                .filter((id) => id !== null && id !== undefined)
                .map((id) => Number(id)),
        [teachingCourses],
    );

    // Real lecturers self-register with role='student' and connect their Canvas token (v0.8 D12).
    const isCanvasTeacher = teachingCourses.length > 0;
    const canAccessLecturerTools =
        user?.role === 'lecturer' || user?.role === 'admin' || isCanvasTeacher;

    const value = useMemo(
        () => ({
            user,
            loading,
            login,
            register,
            logout,
            completeTokenSignIn,
            teachingCourses,
            teachingCourseIds,
            isCanvasTeacher,
            canAccessLecturerTools,
            refreshTeachingCourses,
        }),
        [
            user,
            loading,
            login,
            register,
            logout,
            completeTokenSignIn,
            teachingCourses,
            teachingCourseIds,
            isCanvasTeacher,
            canAccessLecturerTools,
            refreshTeachingCourses,
        ],
    );

    return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAuth must be used inside <AuthProvider>');
    return ctx;
}
