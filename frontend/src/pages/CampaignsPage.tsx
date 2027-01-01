import React, { useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { PendingImageThumbnail } from '@/components/ui/AttachmentPreview';
import { ContactPicker } from '@/components/ui/ContactPicker';
import grapesjs, { Editor } from 'grapesjs';
import 'grapesjs/dist/css/grapes.min.css';
import newsletterPreset from 'grapesjs-preset-newsletter';
import { toast } from 'sonner';
import { Plus, Play, Pause, XCircle, Eye, X, Send, CheckCircle2, MailOpen, MousePointerClick, AlertTriangle, UserMinus, Sparkles, Code2, LayoutTemplate, Paperclip, Trash2, RotateCcw, ChevronLeft, ChevronRight, ArrowLeft } from 'lucide-react';

const GRAPES_TEXT_TAGS = [
  'br', 'b', 'i', 'u', 'a', 'ul', 'ol', 'strong', 'em', 'span', 'small', 's', 'sub', 'sup', 'mark',
];

const stripOuterBody = (html: string) =>
  html.replace(/^\s*<body[^>]*>/i, '').replace(/<\/body>\s*$/i, '').trim();

const formatRate = (value: number | undefined) => `${Number(value ?? 0).toLocaleString(undefined, { maximumFractionDigits: 2 })}%`;

export const CampaignsPage: React.FC = () => {
  const qc = useQueryClient();
  const [showWizard, setShowWizard] = useState(false);
  const [page, setPage] = useState(1);
  const [selectedCampaignId, setSelectedCampaignId] = useState<number | null>(null);
  const [name, setName] = useState('');
  const [senderId, setSenderId] = useState('');
  const [templateId, setTemplateId] = useState('');
  const [selectedGroupIds, setSelectedGroupIds] = useState<number[]>([]);
  const [selectedContactIds, setSelectedContactIds] = useState<number[]>([]);
  const [ccInput, setCcInput] = useState('');
  const [subject, setSubject] = useState('');
  const [htmlContent, setHtmlContent] = useState('<p>Hi {{first_name}},</p><p>We would love to connect with {{company}}.</p>');
  const [editorTab, setEditorTab] = useState<'visual' | 'preview' | 'code'>('visual');
  const [aiEnabled, setAiEnabled] = useState(false);
  const [researchDepth, setResearchDepth] = useState('standard');
  const [tone, setTone] = useState('professional');
  const [length, setLength] = useState('medium');
  const [instructions, setInstructions] = useState('');
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const editorRef = useRef<HTMLDivElement>(null);
  const gjsInstance = useRef<Editor | null>(null);
  const htmlContentRef = useRef(htmlContent);
  htmlContentRef.current = htmlContent;
  const navigate = useNavigate();

  const { data: campaigns, isError: campaignsError, refetch: refetchCampaigns } = useQuery({
    queryKey: ['campaigns', page],
    queryFn: async () => (await api.get('/campaigns', { params: { page } })).data,
    refetchInterval: 5000,
  });

  const { data: senders } = useQuery({
    queryKey: ['senders'],
    queryFn: async () => (await api.get('/senders')).data.data,
  });

  const { data: groups } = useQuery({
    queryKey: ['groups'],
    queryFn: async () => (await api.get('/groups')).data.data,
  });

  const { data: templates } = useQuery({
    queryKey: ['templates'],
    queryFn: async () => (await api.get('/templates')).data.data,
  });

  const { data: campaignDetails } = useQuery({
    queryKey: ['campaign-details', selectedCampaignId],
    queryFn: async () => (await api.get(`/campaigns/${selectedCampaignId}/analytics`)).data,
    enabled: !!selectedCampaignId,
    refetchInterval: 3000,
  });

  const createMutation = useMutation({
    mutationFn: async (payload: any) => {
      const response = await api.post('/campaigns', payload);
      const id = response.data?.data?.id;
      if (id && pendingFiles.length > 0) {
        for (const file of pendingFiles) {
          const formData = new FormData();
          formData.append('file', file);
          await api.post(`/campaigns/${id}/attachments`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
          });
        }
      }
      return response;
    },
    onSuccess: (response) => {
      toast.success('Campaign created as draft');
      const id = response.data?.data?.id;
      setShowWizard(false);
      setName('');
      setSubject('');
      setTemplateId('');
      setSelectedGroupIds([]);
      setSelectedContactIds([]);
      setCcInput('');
      setPendingFiles([]);
      qc.invalidateQueries({ queryKey: ['campaigns'] });
      if (aiEnabled && id) {
        navigate(`/campaigns/${id}/ai`, {
          state: {
            researchDepth,
            tone,
            length,
            instructions,
          },
        });
      } else if (id) {
        navigate(`/campaigns/${id}`);
      }
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to create campaign')),
  });

  const launchMutation = useMutation({
    mutationFn: (id: number) => api.post(`/campaigns/${id}/launch`),
    onSuccess: () => {
      toast.success('Campaign queued for sending');
      qc.invalidateQueries({ queryKey: ['campaigns'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Launch failed')),
  });

  const pauseMutation = useMutation({
    mutationFn: (id: number) => api.post(`/campaigns/${id}/pause`),
    onSuccess: () => {
      toast.success('Campaign paused');
      qc.invalidateQueries({ queryKey: ['campaigns'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to pause campaign')),
  });

  const cancelMutation = useMutation({
    mutationFn: (id: number) => api.post(`/campaigns/${id}/cancel`),
    onSuccess: () => {
      toast.success('Campaign cancelled');
      qc.invalidateQueries({ queryKey: ['campaigns'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to cancel campaign')),
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/campaigns/${id}`),
    onSuccess: () => {
      toast.success('Campaign deleted');
      qc.invalidateQueries({ queryKey: ['campaigns'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to delete campaign')),
  });

  const retryFailedMutation = useMutation({
    mutationFn: (id: number) => api.post(`/campaigns/${id}/retry-failed`),
    onSuccess: (res) => {
      toast.success(res.data?.message || 'Failed recipients queued for retry');
      qc.invalidateQueries({ queryKey: ['campaigns'] });
      qc.invalidateQueries({ queryKey: ['campaign-details', selectedCampaignId] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to retry failed recipients')),
  });

  const extractInlinedHtml = (editor: Editor): string => {
    try {
      const inlined = editor.runCommand('gjs-get-inlined-html');
      if (typeof inlined === 'string' && inlined.trim()) {
        return stripOuterBody(inlined);
      }
    } catch {
      // Fallback to raw HTML + style block if inline command is unavailable
    }
    const html = stripOuterBody(editor.getHtml() || '');
    const css = (editor.getCss() || '').trim();
    return css ? `<style>\n${css}\n</style>\n${html}` : html;
  };

  useEffect(() => {
    if (!showWizard || !editorRef.current) return;

    const editor = grapesjs.init({
      container: editorRef.current,
      height: '460px',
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
    editor.setComponents(stripOuterBody(htmlContentRef.current));

    return () => {
      editor.destroy();
      if (gjsInstance.current === editor) {
        gjsInstance.current = null;
      }
    };
  }, [showWizard]);

  const switchEditorTab = (nextTab: 'visual' | 'preview' | 'code') => {
    if (nextTab === editorTab) return;
    if (editorTab === 'visual' && gjsInstance.current) {
      setHtmlContent(extractInlinedHtml(gjsInstance.current));
    } else if (nextTab === 'visual' && gjsInstance.current) {
      gjsInstance.current.setComponents(stripOuterBody(htmlContent));
    }
    setEditorTab(nextTab);
  };

  const handleTemplateChange = (id: string) => {
    setTemplateId(id);
    const tpl = templates?.find((t: any) => String(t.id) === id);
    if (tpl) {
      if (tpl.subject && !subject) setSubject(tpl.subject);
      if (tpl.html_content) {
        setHtmlContent(tpl.html_content);
        if (gjsInstance.current) {
          if (tpl.design_json) {
            try {
              gjsInstance.current.loadProjectData(JSON.parse(tpl.design_json));
              return;
            } catch {
              // Fall back to HTML content
            }
          }
          gjsInstance.current.setComponents(stripOuterBody(tpl.html_content));
        }
      }
    }
  };

  const toggleGroup = (id: number) => {
    setSelectedGroupIds((prev) =>
      prev.includes(id) ? prev.filter((g) => g !== id) : [...prev, id]
    );
  };

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">{showWizard ? 'New Campaign' : 'Campaigns'}</h1>
          <p className="text-sm text-slate-500">
            {showWizard
              ? 'Draft your campaign details, target groups, and email content'
              : 'Create, validate, schedule, and monitor bulk email campaigns'}
          </p>
        </div>
        {showWizard ? (
          <button
            type="button"
            onClick={() => setShowWizard(false)}
            className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
          >
            <ArrowLeft className="w-4 h-4" />
            Back to Campaigns
          </button>
        ) : (
          <button
            onClick={() => setShowWizard(true)}
            className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
          >
            <Plus className="w-4 h-4" />
            New Campaign
          </button>
        )}
      </div>

      {!showWizard && (
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        {[
          { label: 'Sent', value: campaigns?.summary?.sent ?? 0, hint: `${campaigns?.summary?.campaigns ?? 0} campaigns`, icon: Send, color: 'text-blue-600' },
          { label: 'Delivered', value: campaigns?.summary?.delivered ?? 0, hint: formatRate(campaigns?.summary?.delivery_rate), icon: CheckCircle2, color: 'text-emerald-600' },
          { label: 'Unique opens', value: campaigns?.summary?.unique_opens ?? 0, hint: formatRate(campaigns?.summary?.open_rate), icon: MailOpen, color: 'text-indigo-600' },
          { label: 'Unique clicks', value: campaigns?.summary?.unique_clicks ?? 0, hint: formatRate(campaigns?.summary?.click_rate), icon: MousePointerClick, color: 'text-violet-600' },
        ].map((card) => {
          const Icon = card.icon;
          return (
            <div key={card.label} className="bg-white px-4 py-3 rounded-lg border border-slate-200 shadow-sm">
              <div className="flex items-center justify-between">
                <span className="text-xs font-medium text-slate-500">{card.label}</span>
                <Icon className={`w-3.5 h-3.5 ${card.color}`} />
              </div>
              <div className="mt-1 flex items-baseline gap-2">
                <p className="text-xl font-semibold text-slate-900">{Number(card.value).toLocaleString()}</p>
                <p className="text-xs text-slate-500">{card.hint}</p>
              </div>
            </div>
          );
        })}
        </div>
      )}

      {showWizard && (
        <form
          onSubmit={(e) => {
            e.preventDefault();
            const finalHtml =
              editorTab === 'visual' && gjsInstance.current
                ? extractInlinedHtml(gjsInstance.current)
                : htmlContent;
            createMutation.mutate({
              name,
              sender_identity_id: Number(senderId),
              email_template_id: templateId ? Number(templateId) : null,
              target_group_ids: selectedGroupIds,
              target_contact_ids: selectedContactIds,
              cc_emails: ccInput
                .split(',')
                .map((e) => e.trim())
                .filter(Boolean),
              subject,
              html_content: finalHtml,
              type: 'outreach',
            });
          }}
          className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm space-y-4"
        >
          <h2 className="text-base font-semibold text-slate-900">Create Campaign</h2>
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            <input required placeholder="Campaign Name *" value={name} onChange={(e) => setName(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm" />
            <select required value={senderId} onChange={(e) => setSenderId(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm">
              <option value="">Select Sender Identity *</option>
              {senders?.map((s: any) => (
                <option key={s.id} value={s.id}>{s.display_name} &lt;{s.email}&gt;</option>
              ))}
            </select>
            <select value={templateId} onChange={(e) => handleTemplateChange(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm">
              <option value="">Load from Template (optional)</option>
              {templates?.map((t: any) => (
                <option key={t.id} value={t.id}>{t.name}</option>
              ))}
            </select>
          </div>

          <div>
            <label className="block text-xs font-medium text-slate-600 mb-1.5">
              Target Contact Groups (leave groups & contacts empty to send to all active contacts)
            </label>
            <div className="flex flex-wrap gap-2">
              {groups?.map((g: any) => {
                const active = selectedGroupIds.includes(g.id);
                return (
                  <button
                    type="button"
                    key={g.id}
                    onClick={() => toggleGroup(g.id)}
                    className={`px-3 py-1.5 rounded-full text-xs font-medium border transition-colors ${
                      active
                        ? 'bg-blue-600 text-white border-blue-600'
                        : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                    }`}
                  >
                    {g.name} ({g.contacts_count ?? 0})
                  </button>
                );
              })}
            </div>
          </div>

          <ContactPicker selectedIds={selectedContactIds} onChange={setSelectedContactIds} />

          <div>
            <label className="block text-xs font-medium text-slate-600 mb-1">
              CC Emails (optional, comma-separated)
            </label>
            <input
              type="text"
              placeholder="e.g. manager@company.com, team@company.com"
              value={ccInput}
              onChange={(e) => setCcInput(e.target.value)}
              className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
            />
          </div>

          <input required placeholder="Subject Line *" value={subject} onChange={(e) => setSubject(e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />

          <div className="space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2 bg-slate-50 px-3 py-2 rounded-md border border-slate-200">
              <span className="text-xs font-medium text-slate-700">Email Content</span>
              <div className="inline-flex rounded-md border border-slate-300 bg-white p-0.5 text-xs font-medium">
                <button
                  type="button"
                  onClick={() => switchEditorTab('visual')}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded ${
                    editorTab === 'visual' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  <LayoutTemplate className="w-3.5 h-3.5" />
                  Visual Builder
                </button>
                <button
                  type="button"
                  onClick={() => switchEditorTab('preview')}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded ${
                    editorTab === 'preview' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  <Eye className="w-3.5 h-3.5" />
                  Preview
                </button>
                <button
                  type="button"
                  onClick={() => switchEditorTab('code')}
                  className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded ${
                    editorTab === 'code' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  <Code2 className="w-3.5 h-3.5" />
                  HTML Code
                </button>
              </div>
            </div>

            <div
              ref={editorRef}
              className={`border border-slate-200 rounded-md overflow-hidden ${editorTab === 'visual' ? '' : 'hidden'}`}
            />

            {editorTab === 'preview' && (
              <iframe
                title="Campaign email preview"
                sandbox=""
                srcDoc={htmlContent}
                className="w-full h-[460px] border border-slate-200 rounded-md bg-white"
              />
            )}

            {editorTab === 'code' && (
              <textarea
                rows={14}
                value={htmlContent}
                onChange={(e) => setHtmlContent(e.target.value)}
                className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm font-mono"
              />
            )}
          </div>

          <div className="rounded-lg border border-slate-200 p-4 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="text-xs font-medium text-slate-700 inline-flex items-center gap-1.5">
                <Paperclip className="w-3.5 h-3.5" />
                Attachments (optional, max 10 MB per file / 20 MB total)
              </span>
              <label className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-white border border-slate-300 hover:bg-slate-50 rounded-md text-xs font-medium text-slate-700 cursor-pointer">
                <Paperclip className="w-3.5 h-3.5" />
                Add file
                <input
                  type="file"
                  multiple
                  accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,.png,.jpg,.jpeg,.gif,.webp,.ppt,.pptx"
                  className="hidden"
                  onChange={(e) => {
                    const files = Array.from(e.target.files || []);
                    if (files.length > 0) {
                      setPendingFiles((prev) => [...prev, ...files]);
                    }
                    e.target.value = '';
                  }}
                />
              </label>
            </div>
            {pendingFiles.length > 0 && (
              <ul className="divide-y divide-slate-100 rounded-md border border-slate-200 bg-slate-50 text-xs">
                {pendingFiles.map((file, idx) => (
                  <li key={`${file.name}-${idx}`} className="flex items-center justify-between gap-2 px-3 py-2">
                    <div className="flex items-center gap-2.5 min-w-0">
                      <PendingImageThumbnail file={file} />
                      <span className="truncate text-slate-700">
                        {file.name} <span className="text-slate-400">({(file.size / 1024).toFixed(1)} KB)</span>
                      </span>
                    </div>
                    <button
                      type="button"
                      onClick={() => setPendingFiles((prev) => prev.filter((_, i) => i !== idx))}
                      className="text-slate-400 hover:text-red-600 p-1 shrink-0"
                      title="Remove attachment"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>

          <div className="rounded-lg border border-slate-200 p-4 space-y-3">
            <label className="flex items-start gap-3 text-sm text-slate-800">
              <input type="checkbox" className="mt-1" checked={aiEnabled} onChange={(e) => setAiEnabled(e.target.checked)} />
              <span>
                <span className="font-medium">Generate personalised emails using AI</span>
                <span className="block text-xs text-slate-500">Each contact gets a separate draft from company research. Nothing is sent until you approve it. Human approval stays on.</span>
              </span>
            </label>
            {aiEnabled && (
              <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                <label className="text-xs text-slate-600 space-y-1">
                  <span className="font-medium">Research depth</span>
                  <select value={researchDepth} onChange={(e) => setResearchDepth(e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm">
                    <option value="basic">Basic: website and about page</option>
                    <option value="standard">Standard: services, products, and public pages</option>
                    <option value="deep">Deep: broader public information</option>
                  </select>
                </label>
                <label className="text-xs text-slate-600 space-y-1">
                  <span className="font-medium">Email tone</span>
                  <select value={tone} onChange={(e) => setTone(e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm">
                    <option value="professional">Professional and conversational</option>
                    <option value="friendly">Friendly and approachable</option>
                    <option value="direct">Short and direct</option>
                    <option value="custom">Custom instructions</option>
                  </select>
                </label>
                <label className="text-xs text-slate-600 space-y-1">
                  <span className="font-medium">Email length</span>
                  <select value={length} onChange={(e) => setLength(e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm">
                    <option value="short">Short</option>
                    <option value="medium">Medium</option>
                    <option value="detailed">Detailed</option>
                  </select>
                </label>
                <textarea
                  value={instructions}
                  onChange={(e) => setInstructions(e.target.value)}
                  rows={3}
                  placeholder="Campaign instructions, for example: introduce our software services and avoid sounding promotional."
                  className="md:col-span-3 w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                />
                <p className="md:col-span-3 text-xs text-slate-500">Saving the campaign does not start research. You will choose Generate on the next screen. Selected groups: {selectedGroupIds.length === 0 ? 'all eligible contacts' : selectedGroupIds.length}.</p>
              </div>
            )}
          </div>

          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setShowWizard(false)} className="px-4 py-2 text-sm text-slate-600">Cancel</button>
            <button type="submit" className="px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-md">Save Draft</button>
          </div>
        </form>
      )}

      {!showWizard && (
        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full min-w-[720px] table-fixed text-sm text-left lg:min-w-0">
            <thead className="bg-slate-50 text-slate-500 border-b border-slate-200">
              <tr>
                <th className="w-[4%] px-3 py-3 font-medium">#</th>
                <th className="w-[20%] px-3 py-3 font-medium">Campaign</th>
                <th className="w-[14%] px-3 py-3 font-medium">Sender</th>
                <th className="w-[7%] px-2 py-3 font-medium">Sent</th>
                <th className="w-[8%] px-2 py-3 font-medium">Delivered</th>
                <th className="w-[7%] px-2 py-3 font-medium">Opens</th>
                <th className="w-[7%] px-2 py-3 font-medium">Clicks</th>
                <th className="w-[8%] px-2 py-3 font-medium">Bounced</th>
                <th className="w-[11%] px-2 py-3 font-medium">Status</th>
                <th className="w-[14%] px-3 py-3 text-right font-medium">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200">
              {campaignsError ? (
                <tr>
                  <td colSpan={10} className="px-6 py-8 text-center text-slate-500">
                    Could not load campaigns.{' '}
                    <button type="button" onClick={() => refetchCampaigns()} className="text-blue-600 hover:underline">
                      Retry
                    </button>
                  </td>
                </tr>
              ) : campaigns?.data?.length > 0 ? (
                campaigns.data.map((c: any, idx: number) => (
                  <tr key={c.id} className="hover:bg-slate-50">
                    <td className="px-3 py-3 text-slate-400 tabular-nums">{(campaigns.from ?? 1) + idx}</td>
                    <td className="px-3 py-3 font-medium text-slate-900">
                      <Link to={`/campaigns/${c.id}`} className="block truncate hover:text-blue-600 hover:underline" title={c.name}>
                        {c.name}
                      </Link>
                      {c.pause_reason && (
                        <p className="mt-0.5 truncate text-xs font-normal text-slate-500" title={c.pause_reason}>
                          {c.pause_reason}
                        </p>
                      )}
                    </td>
                    <td className="truncate px-3 py-3 text-slate-600" title={c.sender_identity?.email}>{c.sender_identity?.email}</td>
                    <td className="px-2 py-3 text-slate-600">{c.sent_count}</td>
                    <td className="px-2 py-3 text-slate-600">{c.delivered_count}</td>
                    <td className="px-2 py-3 text-slate-600">{c.unique_open_count}</td>
                    <td className="px-2 py-3 text-slate-600">{c.unique_click_count}</td>
                    <td className="px-2 py-3 text-slate-600">{(c.hard_bounce_count ?? 0) + (c.soft_bounce_count ?? 0)}</td>
                    <td className="px-2 py-3"><StatusBadge status={c.status} /></td>
                    <td className="space-x-1 whitespace-nowrap px-3 py-3 text-right">
                      <Link to={`/campaigns/${c.id}`} title="View details & attachments" className="inline-flex p-1.5 text-slate-600 hover:bg-slate-100 rounded">
                        <Eye className="w-4 h-4" />
                      </Link>
                      <Link to={`/campaigns/${c.id}/ai`} title="AI drafts" className="inline-flex p-1.5 text-blue-600 hover:bg-blue-50 rounded">
                        <Sparkles className="w-4 h-4" />
                      </Link>
                      {['draft', 'scheduled', 'paused', 'failed'].includes(c.status) && (
                        <button
                          onClick={() => launchMutation.mutate(c.id)}
                          disabled={launchMutation.isPending}
                          title={c.status === 'draft' || c.status === 'scheduled' ? 'Launch' : 'Resume'}
                          className="p-1.5 text-emerald-600 hover:bg-emerald-50 rounded disabled:opacity-50"
                        >
                          <Play className="w-4 h-4" />
                        </button>
                      )}
                      {['queued', 'sending'].includes(c.status) && (
                        <button onClick={() => pauseMutation.mutate(c.id)} title="Pause" className="p-1.5 text-amber-600 hover:bg-amber-50 rounded">
                          <Pause className="w-4 h-4" />
                        </button>
                      )}
                      {c.failed_recipients_count > 0 && !['queued', 'sending', 'cancelled'].includes(c.status) && (
                        <button
                          onClick={() => retryFailedMutation.mutate(c.id)}
                          disabled={retryFailedMutation.isPending}
                          title={`Retry ${c.failed_recipients_count} failed`}
                          className="p-1.5 text-blue-600 hover:bg-blue-50 rounded disabled:opacity-50"
                        >
                          <RotateCcw className="w-4 h-4" />
                        </button>
                      )}
                      {!['completed', 'cancelled'].includes(c.status) && (
                        <button onClick={() => cancelMutation.mutate(c.id)} title="Cancel" className="p-1.5 text-red-600 hover:bg-red-50 rounded">
                          <XCircle className="w-4 h-4" />
                        </button>
                      )}
                      {['draft', 'scheduled', 'cancelled'].includes(c.status) && (
                        <button
                          onClick={() => {
                            if (window.confirm(`Delete campaign "${c.name}"?`)) {
                              deleteMutation.mutate(c.id);
                            }
                          }}
                          disabled={deleteMutation.isPending}
                          title="Delete"
                          className="p-1.5 text-slate-400 hover:text-red-600 hover:bg-red-50 rounded disabled:opacity-50"
                        >
                          <Trash2 className="w-4 h-4" />
                        </button>
                      )}
                    </td>
                  </tr>
                ))
              ) : (
                <tr><td colSpan={10} className="px-6 py-8 text-center text-slate-400">No campaigns found.</td></tr>
              )}
            </tbody>
          </table>
        </div>
        {(campaigns?.total ?? 0) > 0 && (
          <div className="px-4 py-3 border-t border-slate-200 flex items-center justify-between text-xs text-slate-600">
            <span>
              Showing {campaigns.from ?? 0}–{campaigns.to ?? 0} of {campaigns.total ?? 0} campaigns
            </span>
            {(campaigns?.last_page ?? 1) > 1 && (
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  disabled={(campaigns?.current_page ?? 1) <= 1}
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  className="inline-flex items-center gap-1 px-2.5 py-1 border border-slate-300 rounded hover:bg-slate-50 disabled:opacity-40"
                >
                  <ChevronLeft className="w-3.5 h-3.5" />
                  Prev
                </button>
                <span className="px-1 text-slate-500">
                  Page {campaigns.current_page ?? 1} of {campaigns.last_page ?? 1}
                </span>
                <button
                  type="button"
                  disabled={(campaigns?.current_page ?? 1) >= (campaigns?.last_page ?? 1)}
                  onClick={() => setPage((p) => Math.min(campaigns.last_page ?? 1, p + 1))}
                  className="inline-flex items-center gap-1 px-2.5 py-1 border border-slate-300 rounded hover:bg-slate-50 disabled:opacity-40"
                >
                  Next
                  <ChevronRight className="w-3.5 h-3.5" />
                </button>
              </div>
            )}
          </div>
        )}
        </div>
      )}

      {selectedCampaignId && campaignDetails && (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
          <div className="bg-white rounded-xl max-w-4xl w-full max-h-[85vh] flex flex-col overflow-hidden shadow-lg">
            <div className="px-6 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
              <div>
                <h3 className="font-semibold text-slate-900">{campaignDetails.campaign?.name}</h3>
                <p className="text-xs text-slate-500">Subject: {campaignDetails.campaign?.subject}</p>
              </div>
              <div className="flex items-center gap-2">
                {campaignDetails.recipients?.data?.some((r: any) => r.status === 'failed') &&
                  !['queued', 'sending', 'cancelled'].includes(campaignDetails.campaign?.status) && (
                  <button
                    type="button"
                    onClick={() => retryFailedMutation.mutate(campaignDetails.campaign.id)}
                    disabled={retryFailedMutation.isPending}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-xs font-medium rounded-md disabled:opacity-50"
                  >
                    <RotateCcw className="w-3.5 h-3.5" />
                    {retryFailedMutation.isPending ? 'Retrying...' : 'Retry Failed'}
                  </button>
                )}
                <button onClick={() => setSelectedCampaignId(null)} className="text-slate-400 hover:text-slate-700">
                  <X className="w-5 h-5" />
                </button>
              </div>
            </div>
            <div className="p-6 overflow-y-auto space-y-5">
              <div className="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs">
                <div className="p-3 bg-slate-50 rounded-lg border border-slate-200">
                  <span className="text-slate-500 block">Status</span>
                  <div className="mt-1"><StatusBadge status={campaignDetails.campaign?.status} /></div>
                </div>
                <div className="p-3 bg-slate-50 rounded-lg border border-slate-200">
                  <span className="text-slate-500 block">Recipients</span>
                  <span className="text-base font-semibold text-slate-900">{campaignDetails.campaign?.total_recipients ?? 0}</span>
                </div>
                <div className="p-3 bg-slate-50 rounded-lg border border-slate-200">
                  <span className="text-slate-500 block">Sent / Delivered</span>
                  <span className="text-base font-semibold text-slate-900">
                    {campaignDetails.campaign?.sent_count ?? 0} / {campaignDetails.campaign?.delivered_count ?? 0}
                  </span>
                </div>
                <div className="p-3 bg-slate-50 rounded-lg border border-slate-200">
                  <span className="text-slate-500 block">Template ID / Groups</span>
                  <span className="text-sm font-medium text-slate-900">
                    {campaignDetails.campaign?.email_template_id ? `#${campaignDetails.campaign.email_template_id}` : 'Custom'} /{' '}
                    {campaignDetails.campaign?.target_group_ids?.length
                      ? campaignDetails.campaign.target_group_ids.join(', ')
                      : 'All'}
                  </span>
                </div>
              </div>

              <div>
                <h4 className="text-sm font-semibold text-slate-900 mb-3">Tracking summary</h4>
                <div className="grid grid-cols-2 md:grid-cols-3 gap-3">
                  {[
                    { label: 'Delivered', value: campaignDetails.summary?.delivered ?? 0, rate: formatRate(campaignDetails.summary?.delivery_rate), icon: CheckCircle2, color: 'text-emerald-600' },
                    { label: 'Unique opens', value: campaignDetails.summary?.unique_opens ?? 0, rate: formatRate(campaignDetails.summary?.open_rate), icon: MailOpen, color: 'text-indigo-600' },
                    { label: 'Unique clicks', value: campaignDetails.summary?.unique_clicks ?? 0, rate: formatRate(campaignDetails.summary?.click_rate), icon: MousePointerClick, color: 'text-violet-600' },
                    { label: 'Bounced', value: campaignDetails.summary?.bounced ?? 0, rate: formatRate(campaignDetails.summary?.bounce_rate), icon: AlertTriangle, color: 'text-amber-600' },
                    { label: 'Complaints', value: campaignDetails.summary?.complaints ?? 0, rate: formatRate(campaignDetails.summary?.complaint_rate), icon: AlertTriangle, color: 'text-red-600' },
                    { label: 'Unsubscribes', value: campaignDetails.summary?.unsubscribes ?? 0, rate: formatRate(campaignDetails.summary?.unsubscribe_rate), icon: UserMinus, color: 'text-slate-600' },
                  ].map((item) => {
                    const Icon = item.icon;
                    return (
                      <div key={item.label} className="p-3 rounded-lg border border-slate-200 bg-white">
                        <div className="flex items-center justify-between text-xs text-slate-500">
                          <span>{item.label}</span>
                          <Icon className={`w-3.5 h-3.5 ${item.color}`} />
                        </div>
                        <p className="mt-1 text-lg font-semibold text-slate-900">{Number(item.value).toLocaleString()}</p>
                        <p className="text-xs text-slate-500">{item.rate}</p>
                      </div>
                    );
                  })}
                </div>
              </div>

              <div className="border border-slate-200 rounded-lg overflow-hidden">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 text-slate-500 border-b border-slate-200">
                    <tr>
                      <th className="px-4 py-2.5 font-medium">Recipient</th>
                      <th className="px-4 py-2.5 font-medium">Status</th>
                      <th className="px-4 py-2.5 font-medium">Opens</th>
                      <th className="px-4 py-2.5 font-medium">Clicks</th>
                      <th className="px-4 py-2.5 font-medium">Details / Error</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {campaignDetails.recipients?.data?.length > 0 ? (
                      campaignDetails.recipients.data.map((r: any) => (
                        <tr key={r.id}>
                          <td className="px-4 py-2.5 font-medium text-slate-900">{r.email}</td>
                          <td className="px-4 py-2.5"><StatusBadge status={r.status} /></td>
                          <td className="px-4 py-2.5 text-slate-600">{r.open_count ?? 0}</td>
                          <td className="px-4 py-2.5 text-slate-600">{r.click_count ?? 0}</td>
                          <td className="px-4 py-2.5 text-slate-500">{r.bounce_reason || r.ses_message_id || '-'}</td>
                        </tr>
                      ))
                    ) : (
                      <tr><td colSpan={5} className="px-4 py-6 text-center text-slate-400">No recipients queued yet.</td></tr>
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
