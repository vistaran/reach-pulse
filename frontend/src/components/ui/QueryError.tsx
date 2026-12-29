import React from 'react';

export const QueryError: React.FC<{ message: string; onRetry: () => void }> = ({ message, onRetry }) => (
  <div className="bg-white p-6 rounded-xl border border-slate-200 text-sm text-slate-600">
    <p>{message}</p>
    <button
      type="button"
      onClick={onRetry}
      className="mt-3 px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
    >
      Try again
    </button>
  </div>
);
