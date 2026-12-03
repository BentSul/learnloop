import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import '../css/app.css';
import { AuthProvider } from './auth/AuthContext';
import { GuestOnly, RequireAuth } from './auth/guards';
import Layout from './components/Layout';
import ErrorBoundary from './components/ErrorBoundary';
import CanvasAuthCallback from './pages/CanvasAuthCallback';
import CanvasConnection from './pages/CanvasConnection';
import CourseDetail from './pages/CourseDetail';
import Dashboard from './pages/Dashboard';
import LecturerHub from './pages/LecturerHub';
import LecturerLearnerDetail from './pages/LecturerLearnerDetail';
import Login from './pages/Login';
import NotFound from './pages/NotFound';
import Privacy from './pages/Privacy';
import QuizPlayer from './pages/QuizPlayer';
import Recommendations from './pages/Recommendations';
import Register from './pages/Register';

function App() {
    return (
        <BrowserRouter>
            <AuthProvider>
                <Routes>
                    <Route path="/auth/canvas" element={<CanvasAuthCallback />} />

                    <Route element={<GuestOnly />}>
                        <Route path="/login" element={<Login />} />
                        <Route path="/register" element={<Register />} />
                    </Route>

                    <Route element={<RequireAuth />}>
                        <Route element={<Layout />}>
                            <Route path="/dashboard" element={<Dashboard />} />
                            <Route path="/courses/:courseId" element={<CourseDetail />} />
                            <Route path="/attempts/:attemptId" element={<QuizPlayer />} />
                            <Route path="/recommendations" element={<Recommendations />} />
                            <Route path="/canvas" element={<CanvasConnection />} />
                            <Route path="/privacy" element={<Privacy />} />
                            <Route path="/lecturer" element={<LecturerHub />} />
                            <Route path="/lecturer/courses/:courseId" element={<LecturerHub />} />
                            <Route
                                path="/lecturer/courses/:courseId/learners/:learnerId"
                                element={<LecturerLearnerDetail />}
                            />
                        </Route>
                    </Route>

                    <Route path="/" element={<Navigate to="/dashboard" replace />} />
                    <Route path="*" element={<NotFound />} />
                </Routes>
            </AuthProvider>
        </BrowserRouter>
    );
}

createRoot(document.getElementById('root')).render(
    <StrictMode>
        <ErrorBoundary>
            <App />
        </ErrorBoundary>
    </StrictMode>,
);
