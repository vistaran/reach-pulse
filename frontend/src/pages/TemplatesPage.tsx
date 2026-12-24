import React, { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { QueryError } from '@/components/ui/QueryError';
import grapesjs from 'grapesjs';
import 'grapesjs/dist/css/grapes.min.css';
import newsletterPreset from 'grapesjs-preset-newsletter';
import { toast } from 'sonner';
import { Plus, Trash2, Copy, Eye, X, Pencil } from 'lucide-react';

export const TemplatesPage: React.FC = () => {
  const qc = useQueryClient();
  const [editing, setEditing] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [name, setName] = useState('');
  const [subject, setSubject] = useState('');
  const [initialHtml, setInitialHtml] = useState('');
  const [previewTpl, setPreviewTpl] = useState<any>(null);
  const editorRef = useRef<HTMLDivElement>(null);
  const gjsInstance = useRef<any>(null);

  const { data, isError, refetch } = useQuery({
    queryKey: ['templates'],
    queryFn: async () => (await api.get('/templates')).data.data,
  });

  useEffect(() => {
    if (editing && editorRef.current && !gjsInstance.current) {
      gjsInstance.current = grapesjs.init({
        container: editorRef.current,
        height: '500px',
        storageManager: false,
        plugins: [newsletterPreset],
        pluginsOpts: {
          [newsletterPreset as any]: {},
        },
      });

      if (initialHtml) {
        gjsInstance.current.setComponents(initialHtml);
      }
    }
    return () => {
      if (!editing && gjsInstance.current) {
        gjsInstance.current.destroy();
        gjsInstance.current = null;
      }
    };
  }, [editing, initialHtml]);

  const saveMutation = useMutation({
    mutationFn: (payload: any) =>
      editingId ? api.put(`/templates/${editingId}`, payload) : api.post('/templates', payload),
    onSuccess: () => {
      toast.success(editingId ? 'Template updated' : 'Template saved');
      setEditing(false);
      setEditingId(null);
      setName('');
      setSubject('');
      setInitialHtml('');
      qc.invalidateQueries({ queryKey: ['templates'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, editingId ? 'Failed to update template' : 'Failed to save template')),
  });

  const duplicateMutation = useMutation({
    mutationFn: (id: number) => api.post(`/templates/${id}/duplicate`),
    onSuccess: () => {
      toast.success('Template cloned to your drafts');
      qc.invalidateQueries({ queryKey: ['templates'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to clone template')),
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/templates/${id}`),
    onSuccess: () => {
      toast.success('Template deleted');
      qc.invalidateQueries({ queryKey: ['templates'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to delete template')),
  });

  const openNew = () => {
    setEditingId(null);
    setName('');
    setSubject('');
    setInitialHtml('');
    setEditing(true);
  };

  const openEdit = (t: any) => {
    setEditingId(t.id);
    setName(t.name || '');
    setSubject(t.subject || '');
    setInitialHtml(t.html_content || '');
    setEditing(true);
  };

  const handleSave = () => {
    if (!name.trim()) return toast.error('Template name is required');
    const html = gjsInstance.current?.getHtml() || '<p>Hello {{first_name}},</p>';
    const css = gjsInstance.current?.getCss() || '';
    const fullHtml = css ? `<style>${css}</style>${html}` : html;
    saveMutation.mutate({ name, subject, html_content: fullHtml });
  };

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">Email Templates</h1>
          <p className="text-sm text-slate-500">Design responsive HTML templates or clone a predefined template</p>
        </div>
        <button
          onClick={() => (editing ? setEditing(false) : openNew())}
          className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-md"
        >
          <Plus className="w-4 h-4" />
          {editing ? 'Back to List' : 'New Template'}
        </button>
      </div>

      {editing ? (
        <div className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <input
              placeholder="Template Name *"
              value={name}
              onChange={(e) => setName(e.target.value)}
              className="px-3 py-2 border border-slate-300 rounded-md text-sm"
            />
            <input
              placeholder="Default Subject Line"
              value={subject}
              onChange={(e) => setSubject(e.target.value)}
              className="px-3 py-2 border border-slate-300 rounded-md text-sm"
            />
          </div>
          <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600 bg-slate-50 px-3 py-2 rounded-md border border-slate-200">
            <span className="font-medium text-slate-700">Available Variables (click to copy):</span>
            {[
              '{{first_name}}',
              '{{last_name}}',
              '{{email}}',
              '{{company}}',
              '{{job_title}}',
              '{{website}}',
              '{{unsubscribe_url}}',
            ].map((v) => (
              <button
                key={v}
                type="button"
                onClick={() => {
                  navigator.clipboard.writeText(v);
                  toast.success(`Copied ${v}`);
                }}
                className="px-2 py-0.5 bg-white border border-slate-200 rounded font-mono text-blue-700 hover:bg-blue-50"
              >
                {v}
              </button>
            ))}
          </div>
          <div ref={editorRef} className="border border-slate-200 rounded-md overflow-hidden" />
          <div className="flex justify-end">
            <button
              onClick={handleSave}
              disabled={saveMutation.isPending}
              className="px-5 py-2 bg-blue-600 text-white text-sm font-medium rounded-md disabled:opacity-60"
            >
              {saveMutation.isPending ? 'Saving...' : editingId ? 'Update Template' : 'Save Template'}
            </button>
          </div>
        </div>
      ) : isError ? (
        <QueryError message="Could not load templates." onRetry={() => refetch()} />
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
          {data?.map((t: any) => (
            <div key={t.id} className="bg-white p-5 rounded-xl border border-slate-200 shadow-sm flex flex-col justify-between gap-4">
              <div>
                <div className="flex items-center justify-between gap-2 mb-2">
                  <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-blue-50 text-blue-700 capitalize">
                    {t.category || 'general'}
                  </span>
                  {t.is_draft && (
                    <span className="text-xs text-amber-600 font-medium">Draft</span>
                  )}
                </div>
                <h3 className="font-semibold text-slate-900">{t.name}</h3>
                <p className="text-xs text-slate-500 mt-1 line-clamp-1">{t.subject || 'No default subject'}</p>
              </div>
              <div className="flex items-center justify-end gap-1 pt-3 border-t border-slate-100">
                <button
                  onClick={() => setPreviewTpl(t)}
                  title="Preview"
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 rounded"
                >
                  <Eye className="w-3.5 h-3.5" /> Preview
                </button>
                <button
                  onClick={() => openEdit(t)}
                  title="Edit template"
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 rounded"
                >
                  <Pencil className="w-3.5 h-3.5" /> Edit
                </button>
                <button
                  onClick={() => duplicateMutation.mutate(t.id)}
                  title="Clone template"
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-blue-600 hover:bg-blue-50 rounded"
                >
                  <Copy className="w-3.5 h-3.5" /> Clone
                </button>
                <button
                  onClick={() => deleteMutation.mutate(t.id)}
                  title="Delete"
                  className="p-1.5 text-slate-400 hover:text-red-600 rounded hover:bg-slate-100"
                >
                  <Trash2 className="w-4 h-4" />
                </button>
              </div>
            </div>
          ))}
        </div>
      )}

      {previewTpl && (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
          <div className="bg-white rounded-xl max-w-2xl w-full max-h-[85vh] flex flex-col overflow-hidden shadow-lg">
            <div className="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
              <div>
                <h3 className="font-semibold text-slate-900">{previewTpl.name}</h3>
                <p className="text-xs text-slate-500">Subject: {previewTpl.subject || '-'}</p>
              </div>
              <button onClick={() => setPreviewTpl(null)} className="text-slate-400 hover:text-slate-700">
                <X className="w-5 h-5" />
              </button>
            </div>
            <div className="p-6 overflow-y-auto bg-slate-50">
              <div
                className="bg-white p-6 rounded-lg border border-slate-200"
                dangerouslySetInnerHTML={{ __html: previewTpl.html_content }}
              />
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
