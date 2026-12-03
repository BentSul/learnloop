import { Component } from 'react';

/** Shows a friendly message instead of a blank page if a screen crashes while rendering. */
export default class ErrorBoundary extends Component {
    constructor(props) {
        super(props);
        this.state = { hasError: false };
    }

    static getDerivedStateFromError() {
        return { hasError: true };
    }

    render() {
        if (!this.state.hasError) return this.props.children;

        return (
            <main className="flex min-h-screen items-center justify-center px-4">
                <div role="alert" className="max-w-md rounded-xl bg-white p-8 text-center shadow">
                    <h1 className="text-xl font-semibold text-slate-900">Something went wrong</h1>
                    <p className="mt-2 text-sm text-slate-600">
                        This page hit an unexpected problem. Your data is safe. Reload the page to
                        try again.
                    </p>
                    <button
                        type="button"
                        onClick={() => window.location.reload()}
                        className="mt-5 rounded-md bg-indigo-700 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-800"
                    >
                        Reload page
                    </button>
                </div>
            </main>
        );
    }
}
