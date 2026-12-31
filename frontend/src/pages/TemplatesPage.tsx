import React, { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { QueryError } from '@/components/ui/QueryError';
import grapesjs, { Editor } from 'grapesjs';
import 'grapesjs/dist/css/grapes.min.css';
import newsletterPreset from 'grapesjs-preset-newsletter';
import { toast } from 'sonner';
import { Plus, Trash2, Copy, Eye, X, Pencil, Sparkles, Code2, LayoutTemplate, Loader2, Send } from 'lucide-react';
import { ChevronLeft } from 'lucide-react';

const DEFAULT_STARTER_HTML = `<style>
  .email-wrapper { width: 100%; background-color: #f8fafc; padding: 32px 16px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif; }
  .email-container { width: 600px; max-width: 100%; background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; }
  .email-body { padding: 32px; color: #1e293b; font-size: 15px; line-height: 1.7; }
  .heading { margin: 0 0 16px 0; font-size: 22px; font-weight: 700; color: #0f172a; }
  .paragraph { margin: 0 0 16px 0; color: #334155; }
  .button { display: inline-block; background-color: #2563eb; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px; padding: 12px 24px; border-radius: 6px; }
  .footer { padding: 18px 32px; background-color: #f8fafc; border-top: 1px solid #e2e8f0; font-size: 12px; color: #64748b; text-align: center; }
</style>
<table class="email-wrapper" width="100%" cellpadding="0" cellspacing="0">
  <tr>
    <td align="center">
      <table class="email-container" width="600" cellpadding="0" cellspacing="0">
        <tr>
          <td class="email-body">
            <h1 class="heading">Quick note for {{company | default: "your team"}}</h1>
            <p class="paragraph">Hi {{first_name | default: "there"}},</p>
            <p class="paragraph">Double-click any text block here to type or paste your message. You can also drag blocks from the right panel or switch to HTML Code above.</p>
            <p class="paragraph"><a class="button" href="{{website | default: &quot;https://vistaran.com&quot;}}">Learn More</a></p>
            <p class="paragraph">Best regards,<br/><strong>Vistaran Team</strong></p>
          </td>
        </tr>
        <tr>
          <td class="footer">
            <p style="margin:0;">Vistaran Technologies &bull; <a href="{{unsubscribe_url}}">Unsubscribe</a></p>
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>`;

const GRAPES_TEXT_TAGS = [
  'br', 'b', 'i', 'u', 'a', 'ul', 'ol', 'strong', 'em', 'span', 'small', 's', 'sub', 'sup', 'mark',
];

const stripOuterBody = (html: string) =>
  html.replace(/^\s*<body[^>]*>/i, '').replace(/<\/body>\s*$/i, '').trim();

export const TemplatesPage: React.FC = () => {
  const qc = useQueryClient();
  const [editing, setEditing] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [editorSession, setEditorSession] = useState(0);
  const [editorTab, setEditorTab] = useState<'visual' | 'code'>('visual');
  const [name, setName] = useState('');
  const [subject, setSubject] = useState('');
  const [category, setCategory] = useState('outreach');
  const [initialHtml, setInitialHtml] = useState('');
  const [initialDesignJson, setInitialDesignJson] = useState('');
  const [codeHtml, setCodeHtml] = useState('');
  const [previewTpl, setPreviewTpl] = useState<any>(null);
  const [testTpl, setTestTpl] = useState<any>(null);
  const [testEmail, setTestEmail] = useState('');
  const [testSenderId, setTestSenderId] = useState('');

  // AI template generator state
  const [aiPrompt, setAiPrompt] = useState('');
  const [aiTone, setAiTone] = useState('professional');
  const [aiProvider, setAiProvider] = useState('');
  const [updateExisting, setUpdateExisting] = useState(false);

  const editorRef = useRef<HTMLDivElement>(null);
  const codeRef = useRef<HTMLTextAreaElement>(null);
  const gjsInstance = useRef<Editor | null>(null);

  const { data, isError, refetch } = useQuery({
    queryKey: ['templates'],
    queryFn: async () => (await api.get('/templates')).data.data,
  });

  const { data: aiOptions } = useQuery({
    queryKey: ['ai-options'],
    queryFn: async () => (await api.get('/ai/options')).data,
  });

  const { data: senders } = useQuery({
    queryKey: ['senders'],
    queryFn: async () => (await api.get('/senders')).data.data,
  });

  const testSendMutation = useMutation({
    mutationFn: async ({ id, to_email, sender_identity_id, subject: inlineSubject, html_content }: {
      id?: number | null;
      to_email: string;
      sender_identity_id: number;
      subject?: string;
      html_content?: string;
    }) => {
      const res = id
        ? await api.post(`/templates/${id}/test-send`, { to_email, sender_identity_id })
        : await api.post('/templates/test-send', {
            to_email,
            sender_identity_id,
            subject: inlineSubject,
            html_content,
          });
      return res.data;
    },
    onSuccess: (data) => {
      toast.success(data?.message || 'Test email sent');
      setTestTpl(null);
      setTestEmail('');
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to send test email')),
  });

  const openTestModal = (t: any) => {
    setTestTpl(t);
    if (!testSenderId && senders?.length) {
      const verified = senders.find((s: any) => s.status === 'active' && s.verification_status === 'verified') || senders[0];
      if (verified) setTestSenderId(String(verified.id));
    }
  };

  const openEditorTestModal = () => {
    const currentHtml =
      editorTab === 'visual' && gjsInstance.current
        ? extractInlinedHtml(gjsInstance.current)
        : codeHtml;
    openTestModal({
      id: null,
      name: name || 'Current Editor Template',
      subject: subject || name || 'Template Test',
      html_content: currentHtml,
    });
  };

  const extractEditorSource = (editor: Editor): string => {
    const html = stripOuterBody(editor.getHtml() || '');
    const css = (editor.getCss() || '').trim();
    return css ? `<style>\n${css}\n</style>\n${html}` : html;
  };

  const extractInlinedHtml = (editor: Editor): string => {
    try {
      const inlined = editor.runCommand('gjs-get-inlined-html');
      if (typeof inlined === 'string' && inlined.trim()) {
        return stripOuterBody(inlined);
      }
    } catch {
      // Fallback to raw HTML + style block if inline command is unavailable
    }
    return extractEditorSource(editor);
  };

  const loadIntoEditor = (editor: Editor, html: string, css?: string) => {
    if (css !== undefined) {
      editor.setComponents(stripOuterBody(html));
      editor.setStyle(css);
    } else {
      editor.setComponents(stripOuterBody(html));
    }
  };

  useEffect(() => {
    if (!editing || !editorRef.current) return;

    const editor = grapesjs.init({
      container: editorRef.current,
      height: '560px',
      storageManager: false,
      parser: {
        textTags: GRAPES_TEXT_TAGS,
      },
      plugins: [newsletterPreset],
      pluginsOpts: {
        [newsletterPreset as any]: {
          inlineCss: true,
        },
      },
    });

    gjsInstance.current = editor;

    // Add a quick "Edit Text" toolbar button on text components so typing/pasting is obvious
    editor.on('component:selected', (component: any) => {
      if (!component || !component.isInstanceOf?.('text')) return;
      const toolbar = component.get('toolbar') || [];
      const hasEditBtn = toolbar.some((item: any) => item.id === 'tlb-edit-text');
      if (!hasEditBtn) {
        component.set('toolbar', [
          {
            id: 'tlb-edit-text',
            label: '✎',
            attributes: { title: 'Edit text (or double-click)' },
            command: () => component.trigger('active'),
          },
          ...toolbar,
        ]);
      }
    });

    if (initialDesignJson) {
      try {
        editor.loadProjectData(JSON.parse(initialDesignJson));
      } catch {
        loadIntoEditor(editor, initialHtml || DEFAULT_STARTER_HTML);
      }
    } else {
      loadIntoEditor(editor, initialHtml || DEFAULT_STARTER_HTML);
    }

    setCodeHtml(extractEditorSource(editor));

    return () => {
      editor.destroy();
      if (gjsInstance.current === editor) {
        gjsInstance.current = null;
      }
    };
  }, [editing, editorSession]);

  const saveMutation = useMutation({
    mutationFn: (payload: any) =>
      editingId ? api.put(`/templates/${editingId}`, payload) : api.post('/templates', payload),
    onSuccess: () => {
      toast.success(editingId ? 'Template updated' : 'Template saved');
      setEditing(false);
      setEditingId(null);
      setName('');
      setSubject('');
      setCategory('outreach');
      setInitialHtml('');
      setInitialDesignJson('');
      setCodeHtml('');
      setAiPrompt('');
      setUpdateExisting(false);
      qc.invalidateQueries({ queryKey: ['templates'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, editingId ? 'Failed to update template' : 'Failed to save template')),
  });

  const generateMutation = useMutation({
    mutationFn: (payload: any) => api.post('/templates/ai-generate', payload),
    onSuccess: (res) => {
      const tpl = res.data?.data;
      if (!tpl) return;

      if (!name.trim() || (!editingId && !updateExisting)) {
        setName(tpl.name || name || 'AI Generated Template');
      }
      if (!subject.trim() || !updateExisting) {
        setSubject(tpl.subject || subject);
      }
      if (tpl.category) {
        setCategory(tpl.category);
      }

      if (gjsInstance.current) {
        loadIntoEditor(gjsInstance.current, tpl.html || tpl.full_html, tpl.css || '');
        setCodeHtml(extractEditorSource(gjsInstance.current));
      } else {
        setCodeHtml(tpl.full_html || tpl.html || '');
      }

      setEditorTab('visual');
      toast.success('Template generated for GrapesJS! Double-click any text or select blocks to customize.');
    },
    onError: (err: any) => {
      toast.error(err.response?.data?.message || 'AI template generation failed');
    },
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
    setCategory('outreach');
    setInitialHtml(DEFAULT_STARTER_HTML);
    setInitialDesignJson('');
    setCodeHtml(DEFAULT_STARTER_HTML);
    setEditorTab('visual');
    setUpdateExisting(false);
    setEditorSession((s) => s + 1);
    setEditing(true);
  };

  const openEdit = (t: any) => {
    setEditingId(t.id);
    setName(t.name || '');
    setSubject(t.subject || '');
    setCategory(t.category || 'general');
    setInitialHtml(t.html_content || DEFAULT_STARTER_HTML);
    setInitialDesignJson(t.design_json || '');
    setCodeHtml(t.html_content || DEFAULT_STARTER_HTML);
    setEditorTab('visual');
    setUpdateExisting(true);
    setEditorSession((s) => s + 1);
    setEditing(true);
  };

  const switchEditorTab = (nextTab: 'visual' | 'code') => {
    if (nextTab === editorTab) return;
    if (nextTab === 'code' && gjsInstance.current) {
      setCodeHtml(extractEditorSource(gjsInstance.current));
    } else if (nextTab === 'visual' && gjsInstance.current) {
      loadIntoEditor(gjsInstance.current, codeHtml);
    }
    setEditorTab(nextTab);
  };

  const handleVariableClick = (variable: string) => {
    if (editorTab === 'code' && codeRef.current) {
      const textarea = codeRef.current;
      const start = textarea.selectionStart ?? codeHtml.length;
      const end = textarea.selectionEnd ?? codeHtml.length;
      const updated = codeHtml.slice(0, start) + variable + codeHtml.slice(end);
      setCodeHtml(updated);
      requestAnimationFrame(() => {
        textarea.focus();
        textarea.setSelectionRange(start + variable.length, start + variable.length);
      });
      toast.success(`Inserted ${variable}`);
      return;
    }

    const editor = gjsInstance.current;
    if (editor?.getEditing()) {
      try {
        const doc = editor.Canvas.getDocument();
        doc?.execCommand('insertText', false, variable);
        toast.success(`Inserted ${variable}`);
        return;
      } catch {
        // Fallback to clipboard copy below
      }
    }

    navigator.clipboard.writeText(variable);
    toast.success(`Copied ${variable} — double-click any text block to paste`);
  };

  const handleGenerateWithAi = () => {
    if (!aiPrompt.trim()) {
      toast.error('Enter a prompt describing the email template you want to generate');
      return;
    }

    const currentHtml =
      editorTab === 'code'
        ? codeHtml
        : gjsInstance.current
          ? extractEditorSource(gjsInstance.current)
          : codeHtml;

    generateMutation.mutate({
      prompt: aiPrompt.trim(),
      tone: aiTone,
      category,
      existing_html: updateExisting ? currentHtml : undefined,
      provider: aiProvider || undefined,
    });
  };

  const handleSave = () => {
    if (!name.trim()) return toast.error('Template name is required');

    const editor = gjsInstance.current;
    if (editor && editorTab === 'code') {
      loadIntoEditor(editor, codeHtml);
    }

    const fullHtml = editor ? extractInlinedHtml(editor) : (codeHtml || '<p>Hello {{first_name}},</p>');
    const designJson = editor ? JSON.stringify(editor.getProjectData()) : undefined;

    saveMutation.mutate({
      name: name.trim(),
      subject: subject.trim(),
      category: category.trim() || 'general',
      html_content: fullHtml,
      design_json: designJson,
    });
  };

  const configuredProviders = aiOptions?.providers || [];

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">Email Templates</h1>
          <p className="text-sm text-slate-500">Design responsive HTML templates with AI or the visual builder</p>
        </div>
        <button
          onClick={() => (editing ? setEditing(false) : openNew())}
          className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
        >
          {editing ? 
            <ChevronLeft className="w-4 h-4" />
          :
            <Plus className="w-4 h-4" />
          }
          {editing ? 'Back to List' : 'New Template'}
        </button>
      </div>

      {editing ? (
        <div className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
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
            <select
              value={category}
              onChange={(e) => setCategory(e.target.value)}
              className="px-3 py-2 border border-slate-300 rounded-md text-sm bg-white"
            >
              <option value="outreach">Outreach</option>
              <option value="follow-up">Follow-up</option>
              <option value="marketing">Marketing</option>
              <option value="onboarding">Onboarding</option>
              <option value="newsletter">Newsletter</option>
              <option value="general">General</option>
            </select>
          </div>

          {/* AI Template Generator Prompt Box */}
          <div className="rounded-lg border border-indigo-200 bg-indigo-50/60 p-4 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex items-center gap-2">
                <Sparkles className="w-4 h-4 text-indigo-600" />
                <span className="text-sm font-semibold text-slate-900">Generate Template with AI</span>
                <span className="text-xs text-slate-500">
                  Generates editable GrapesJS newsletter blocks so you can tweak every section visually
                </span>
              </div>
              {configuredProviders.length === 0 && (
                <Link to="/settings/ai" className="text-xs font-medium text-indigo-700 hover:underline">
                  Configure AI API key in Settings →
                </Link>
              )}
            </div>

            <textarea
              rows={2}
              value={aiPrompt}
              onChange={(e) => setAiPrompt(e.target.value)}
              placeholder="Describe the email template you want (e.g., 'Clean B2B outreach email introducing our cloud cost audit, with a navy header, 3 bullet benefits, and a blue Schedule Call button')..."
              className="w-full px-3 py-2 bg-white border border-indigo-200 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />

            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex flex-wrap items-center gap-2">
                <select
                  value={aiTone}
                  onChange={(e) => setAiTone(e.target.value)}
                  className="px-2.5 py-1.5 bg-white border border-slate-300 rounded-md text-xs text-slate-700"
                >
                  <option value="professional">Tone: Professional</option>
                  <option value="friendly">Tone: Friendly</option>
                  <option value="direct">Tone: Direct</option>
                  <option value="persuasive">Tone: Persuasive</option>
                  <option value="casual">Tone: Casual</option>
                </select>

                {configuredProviders.length > 0 && (
                  <select
                    value={aiProvider}
                    onChange={(e) => setAiProvider(e.target.value)}
                    className="px-2.5 py-1.5 bg-white border border-slate-300 rounded-md text-xs text-slate-700"
                  >
                    <option value="">Provider: Default ({aiOptions?.writing_provider || aiOptions?.default_provider})</option>
                    {configuredProviders.map((p: any) => (
                      <option key={p.name} value={p.name}>
                        {p.name} ({p.model})
                      </option>
                    ))}
                  </select>
                )}

                <label className="inline-flex items-center gap-1.5 text-xs text-slate-700 cursor-pointer ml-1">
                  <input
                    type="checkbox"
                    checked={updateExisting}
                    onChange={(e) => setUpdateExisting(e.target.checked)}
                    className="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                  />
                  Update current template
                </label>
              </div>

              <button
                type="button"
                onClick={handleGenerateWithAi}
                disabled={generateMutation.isPending || configuredProviders.length === 0}
                className="inline-flex items-center gap-2 px-4 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold rounded-md disabled:opacity-50"
              >
                {generateMutation.isPending ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    Generating...
                  </>
                ) : (
                  <>
                    <Sparkles className="w-3.5 h-3.5" />
                    {updateExisting ? 'Refine Template' : 'Generate Template'}
                  </>
                )}
              </button>
            </div>
          </div>

          {/* Variables + Mode Switch */}
          <div className="flex flex-wrap items-center justify-between gap-2 bg-slate-50 px-3 py-2 rounded-md border border-slate-200">
            <div className="flex flex-wrap items-center gap-1.5 text-xs text-slate-600">
              <span className="font-medium text-slate-700 mr-1">Variables (click to copy/insert):</span>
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
                  onClick={() => handleVariableClick(v)}
                  className="px-2 py-0.5 bg-white border border-slate-200 rounded font-mono text-blue-700 hover:bg-blue-50"
                >
                  {v}
                </button>
              ))}
            </div>

            <div className="flex items-center gap-2">
              <div className="inline-flex rounded-md border border-slate-300 bg-white p-0.5 text-xs font-medium">
                <button
                  type="button"
                  onClick={() => switchEditorTab('visual')}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded ${editorTab === 'visual' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900'
                    }`}
                >
                  <LayoutTemplate className="w-3.5 h-3.5" />
                  Visual Builder
                </button>
                <button
                  type="button"
                  onClick={() => switchEditorTab('code')}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded ${editorTab === 'code' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900'
                    }`}
                >
                  <Code2 className="w-3.5 h-3.5" />
                  HTML Code
                </button>
              </div>
              <button
                type="button"
                onClick={openEditorTestModal}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium rounded-md"
              >
                <Send className="w-3.5 h-3.5" />
                Send Test
              </button>
            </div>
          </div>

          {editorTab === 'visual' && (
            <p className="text-xs text-slate-500">
              Tip: Double-click any text block on the canvas (or click its ✎ icon) to type or paste content. Use <strong>HTML Code</strong> to paste raw HTML directly.
            </p>
          )}

          <div
            ref={editorRef}
            className={`border border-slate-200 rounded-md overflow-hidden ${editorTab === 'visual' ? '' : 'hidden'}`}
          />

          {editorTab === 'code' && (
            <textarea
              ref={codeRef}
              value={codeHtml}
              onChange={(e) => setCodeHtml(e.target.value)}
              rows={20}
              spellCheck={false}
              placeholder="Type or paste HTML email code here..."
              className="w-full p-4 border border-slate-300 rounded-md font-mono text-xs text-slate-800 bg-slate-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-blue-500"
            />
          )}

          <div className="flex justify-end gap-2">
            <button
              type="button"
              onClick={() => setEditing(false)}
              className="px-4 py-2 text-sm text-slate-600 hover:text-slate-900"
            >
              Cancel
            </button>
            <button
              type="button"
              onClick={openEditorTestModal}
              className="inline-flex items-center gap-1.5 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md"
            >
              <Send className="w-4 h-4" />
              Send Test
            </button>
            <button
              type="button"
              onClick={handleSave}
              disabled={saveMutation.isPending}
              className="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md disabled:opacity-60"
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
              <div className="flex flex-wrap items-center justify-end gap-1 pt-3 border-t border-slate-100">
                <button
                  onClick={() => setPreviewTpl(t)}
                  title="Preview"
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 rounded"
                >
                  <Eye className="w-3.5 h-3.5" /> Preview
                </button>
                <button
                  onClick={() => openTestModal(t)}
                  title="Send test email"
                  className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-50 rounded"
                >
                  <Send className="w-3.5 h-3.5" /> Test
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
              <iframe
                title={`Preview ${previewTpl.name}`}
                sandbox=""
                srcDoc={previewTpl.html_content || ''}
                className="w-full min-h-[420px] bg-white rounded-lg border border-slate-200"
              />
            </div>
          </div>
        </div>
      )}

      {testTpl && (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
          <form
            onSubmit={(e) => {
              e.preventDefault();
              testSendMutation.mutate({
                id: testTpl.id,
                to_email: testEmail,
                sender_identity_id: Number(testSenderId),
                subject: testTpl.subject,
                html_content: testTpl.html_content,
              });
            }}
            className="bg-white rounded-xl max-w-md w-full overflow-hidden shadow-lg"
          >
            <div className="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
              <div>
                <h3 className="font-semibold text-slate-900">Send Test Email</h3>
                <p className="text-xs text-slate-500">{testTpl.name}</p>
              </div>
              <button type="button" onClick={() => setTestTpl(null)} className="text-slate-400 hover:text-slate-700">
                <X className="w-5 h-5" />
              </button>
            </div>
            <div className="p-6 space-y-4">
              <label className="block text-xs font-medium text-slate-700">
                From Sender Identity *
                <select
                  required
                  value={testSenderId}
                  onChange={(e) => setTestSenderId(e.target.value)}
                  className="mt-1 w-full px-3 py-2 bg-white border border-slate-300 rounded-md text-sm font-normal"
                >
                  <option value="">Select Sender Identity *</option>
                  {senders?.map((s: any) => (
                    <option key={s.id} value={s.id}>
                      {s.display_name} &lt;{s.email}&gt;
                    </option>
                  ))}
                </select>
              </label>
              <label className="block text-xs font-medium text-slate-700">
                Recipient Email *
                <input
                  required
                  type="email"
                  value={testEmail}
                  onChange={(e) => setTestEmail(e.target.value)}
                  placeholder="you@example.com"
                  className="mt-1 w-full px-3 py-2 border border-slate-300 rounded-md text-sm font-normal"
                />
              </label>
              <p className="text-xs text-slate-500">
                Variables like <code className="font-mono">{'{{first_name}}'}</code> and <code className="font-mono">{'{{company}}'}</code> will be filled with sample values, and <code className="font-mono">[TEST]</code> will be prefixed to the subject.
              </p>
            </div>
            <div className="px-6 py-3 bg-slate-50 border-t border-slate-200 flex justify-end gap-2">
              <button type="button" onClick={() => setTestTpl(null)} className="px-4 py-2 text-sm text-slate-600 hover:text-slate-900">
                Cancel
              </button>
              <button
                type="submit"
                disabled={testSendMutation.isPending}
                className="inline-flex items-center gap-1.5 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md disabled:opacity-50"
              >
                <Send className="w-3.5 h-3.5" />
                {testSendMutation.isPending ? 'Sending...' : 'Send Test'}
              </button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
};
