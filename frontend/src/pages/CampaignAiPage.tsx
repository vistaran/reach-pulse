import React, { useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { StoredAttachmentThumbnail } from '@/components/ui/AttachmentPreview';
import { toast } from 'sonner';
import { ArrowLeft, Paperclip, Trash2 } from 'lucide-react';

type AiLocationState = {
  researchDepth?: string;
  tone?: string;
  length?: string;
  instructions?: string;
};

export const CampaignAiPage: React.FC = () => {
  const { id } = useParams();
  const location = useLocation();
  const seeded = (location.state || {}) as AiLocationState;
  const qc = useQueryClient();
  const [researchDepth, setResearchDepth] = useState(seeded.researchDepth || 'standard');
  const [tone, setTone] = useState(seeded.tone || 'professional');
  const [length, setLength] = useState(seeded.length || 'medium');
  const [instructions, setInstructions] = useState(seeded.instructions || '');
  const [objective, setObjective] = useState('');
  const [provider, setProvider] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [feedback, setFeedback] = useState('');
  const [confirmBulk, setConfirmBulk] = useState(false);

  const uploadAttachment = useMutation({
    mutationFn: async ({ draftId, file }: { draftId: number; file: File }) => {
      const formData = new FormData();
      formData.append('file', file);
      return api.post(`/campaign-email-drafts/${draftId}/attachments`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
    },
    onSuccess: () => {
      toast.success('Attachment added');
      qc.invalidateQueries({ queryKey: ['ai-drafts', id] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to upload attachment')),
  });

  const removeAttachment = useMutation({
    mutationFn: (attachmentId: number) => api.delete(`/campaign-attachments/${attachmentId}`),
    onSuccess: () => {
      toast.success('Attachment removed');
      qc.invalidateQueries({ queryKey: ['ai-drafts', id] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to remove attachment')),
  });

  const { data: options } = useQuery({
    queryKey: ['ai-options'],
    queryFn: async () => (await api.get('/ai/options')).data,
  });

  const { data: generation } = useQuery({
    queryKey: ['ai-generation', id],
    queryFn: async () => (await api.get(`/campaigns/${id}/ai-generation`)).data,
    refetchInterval: (query) => {
      const status = query.state.data?.data?.status;
      return status === 'queued' || status === 'running' ? 3000 : false;
    },
  });

  const { data: drafts } = useQuery({
    queryKey: ['ai-drafts', id, statusFilter],
    queryFn: async () => (await api.get(`/campaigns/${id}/email-drafts`, { params: { status: statusFilter || undefined, per_page: 10 } })).data,
    enabled: !!generation?.data,
    refetchInterval: generation?.data?.status === 'running' ? 3000 : false,
  });

  const selected = drafts?.data?.find((draft: any) => draft.id === selectedId) || drafts?.data?.[0];

  React.useEffect(() => {
    if (!selected) return;
    setSelectedId(selected.id);
    setSubject(selected.subject || '');
    setBody(selected.email_body || '');
  }, [selected?.id]);

  const start = useMutation({
    mutationFn: () => api.post(`/campaigns/${id}/ai-generation`, {
      research_depth: researchDepth,
      tone,
      length,
      instructions,
      objective,
      writing_provider: provider || null,
    }),
    onSuccess: () => {
      toast.success('Generation started');
      qc.invalidateQueries({ queryKey: ['ai-generation', id] });
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Could not start generation'),
  });

  const retry = useMutation({
    mutationFn: () => api.post(`/campaigns/${id}/ai-generation/retry-failed`),
    onSuccess: () => {
      toast.success('Failed contacts queued');
      qc.invalidateQueries({ queryKey: ['ai-generation', id] });
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Retry failed'),
  });

  const save = useMutation({
    mutationFn: () => api.put(`/campaign-email-drafts/${selected.id}`, { subject, email_body: body }),
    onSuccess: () => {
      toast.success('Draft saved');
      qc.invalidateQueries({ queryKey: ['ai-drafts', id] });
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Save failed'),
  });

  const act = useMutation({
    mutationFn: async (action: 'approve' | 'reject' | 'skip' | 'regenerate') => {
      if (action === 'approve' && selected) {
        const hasEdits =
          subject !== (selected.subject || '') ||
          body !== (selected.email_body || '');
        const needsManualSave =
          !selected.human_edited &&
          !['ready', 'needs_revision', 'approved'].includes(selected.status);
        if ((hasEdits || needsManualSave) && subject.trim() && body.trim()) {
          await api.put(`/campaign-email-drafts/${selected.id}`, {
            subject,
            email_body: body,
          });
        }
      }
      if (action === 'regenerate') {
        return api.post(`/campaign-email-drafts/${selected.id}/regenerate`, { feedback });
      }
      return api.post(`/campaign-email-drafts/${selected.id}/${action}`);
    },
    onSuccess: (_data, action) => {
      toast.success(action === 'approve' ? 'Approved and queued' : 'Draft updated');
      setFeedback('');
      qc.invalidateQueries({ queryKey: ['ai-drafts', id] });
      qc.invalidateQueries({ queryKey: ['ai-generation', id] });
      qc.invalidateQueries({ queryKey: ['campaigns'] });
    },
    onError: (err: any) => toast.error(err.response?.data?.message || err.response?.data?.errors?.draft?.[0] || err.response?.data?.errors?.contact?.[0] || 'Action failed'),
  });

  const bulk = useMutation({
    mutationFn: () => api.post(`/campaigns/${id}/email-drafts/bulk-approve`, { confirm: true }),
    onSuccess: (response) => {
      toast.success(`Queued ${response.data.queued} drafts`);
      setConfirmBulk(false);
      qc.invalidateQueries({ queryKey: ['ai-drafts', id] });
      qc.invalidateQueries({ queryKey: ['campaigns'] });
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Bulk approval failed'),
  });

  const progress = generation?.progress;
  const eligibility = generation?.eligibility;
  const running = generation?.data?.status === 'queued' || generation?.data?.status === 'running';
  const canStartGeneration = !!generation && !generation.data && ['draft', 'scheduled'].includes(generation.campaign_status);
  const research = selected?.company_research;
  const original = (selected?.versions || []).find((version: any) => version.source === 'ai');

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">AI email drafts</h1>
          <p className="text-sm text-slate-500">Research and writing run in the background. You approve every email before it enters the SES queue.</p>
        </div>
        <Link
          to="/campaigns"
          className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md shrink-0"
        >
          <ArrowLeft className="w-4 h-4" />
          Back to Campaigns
        </Link>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        {[
          ['Eligible contacts', eligibility?.eligible_contacts ?? 0],
          ['Missing company info', eligibility?.missing_company ?? 0],
          ['Companies', eligibility?.companies ?? 0],
          ['Human approval', 'Required'],
        ].map(([label, value]) => (
          <div key={String(label)} className="bg-white border border-slate-200 rounded-xl p-4">
            <p className="text-xs text-slate-500">{label}</p>
            <p className="text-xl font-semibold text-slate-900">{value}</p>
          </div>
        ))}
      </div>

      {canStartGeneration && (
        <form
          onSubmit={(event) => {
            event.preventDefault();
            start.mutate();
          }}
          className="bg-white border border-slate-200 rounded-xl p-4 space-y-3"
        >
          <h2 className="font-semibold text-slate-900">Generate personalised emails using AI</h2>
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            <select value={researchDepth} onChange={(e) => setResearchDepth(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm">
              <option value="basic">Basic research</option>
              <option value="standard">Standard research</option>
              <option value="deep">Deep research</option>
            </select>
            <select value={tone} onChange={(e) => setTone(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm">
              <option value="professional">Professional and conversational</option>
              <option value="friendly">Friendly and approachable</option>
              <option value="direct">Short and direct</option>
              <option value="custom">Custom instructions</option>
            </select>
            <select value={length} onChange={(e) => setLength(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm">
              <option value="short">Short</option>
              <option value="medium">Medium</option>
              <option value="detailed">Detailed</option>
            </select>
          </div>
          <select value={provider} onChange={(e) => setProvider(e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm">
            <option value="">Default AI model</option>
            {options?.providers?.map((item: any) => (
              <option key={item.name} value={item.name}>{item.name} · {item.model}</option>
            ))}
          </select>
          <input value={objective} onChange={(e) => setObjective(e.target.value)} placeholder="Campaign objective" className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          <textarea value={instructions} onChange={(e) => setInstructions(e.target.value)} rows={3} placeholder="Introduce our software development services. Focus on operational automation and avoid sounding overly promotional." className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          <p className="text-xs text-slate-500">Estimated workload: {eligibility?.companies ?? 0} companies and {eligibility?.eligible_contacts ?? 0} individual emails. Contacts without company information are listed and skipped by the model.</p>
          <button type="submit" disabled={start.isPending} className="w-full sm:w-auto px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-md disabled:opacity-60">
            {start.isPending ? 'Starting...' : 'Generate'}
          </button>
        </form>
      )}

      {progress && (
        <div className="bg-white border border-slate-200 rounded-xl p-4 space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-semibold text-slate-900">Progress</h2>
            <StatusBadge status={generation?.data?.status || 'draft'} />
          </div>
          <div className="grid grid-cols-2 md:grid-cols-4 gap-2 text-sm">
            {[
              ['Total contacts', progress.total_contacts],
              ['Companies researched', progress.companies_researched],
              ['Emails generated', progress.emails_generated],
              ['Emails reviewed', progress.emails_reviewed],
              ['Ready for review', progress.drafts_ready],
              ['Failed', progress.failed],
              ['Processing', progress.processing],
              ['Approved', progress.approved],
            ].map(([label, value]) => (
              <div key={String(label)} className="rounded-lg bg-slate-50 border border-slate-200 p-3">
                <p className="text-xs text-slate-500">{label}</p>
                <p className="font-semibold text-slate-900">{value}</p>
              </div>
            ))}
          </div>
          {running && <p className="text-xs text-slate-500">You can leave this page. Progress continues on the queue worker.</p>}
          <button onClick={() => retry.mutate()} disabled={retry.isPending || running} className="px-3 py-2 text-sm border border-slate-300 rounded-md disabled:opacity-50">
            Retry failed contacts
          </button>
        </div>
      )}

      {generation?.data && (
        <div className="grid grid-cols-1 lg:grid-cols-5 gap-4">
          <div className="lg:col-span-2 bg-white border border-slate-200 rounded-xl overflow-hidden">
            <div className="p-3 border-b border-slate-200 flex gap-2">
              <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)} className="flex-1 px-2 py-1.5 border border-slate-300 rounded-md text-xs">
                <option value="">All statuses</option>
                <option value="ready">Ready</option>
                <option value="needs_revision">Needs revision</option>
                <option value="generation_failed">Generation failed</option>
                <option value="research_failed">Research failed</option>
                <option value="insufficient_research">Insufficient research</option>
                <option value="sent">Sent</option>
                <option value="skipped">Skipped</option>
                <option value="rejected">Rejected</option>
              </select>
            </div>
            <div className="divide-y divide-slate-100 max-h-[70vh] overflow-y-auto">
              {drafts?.data?.map((draft: any) => (
                <button key={draft.id} onClick={() => setSelectedId(draft.id)} className={`w-full text-left p-3 ${selected?.id === draft.id ? 'bg-blue-50' : ''}`}>
                  <p className="text-sm font-medium text-slate-900">{draft.contact?.first_name || 'Contact'} · {draft.contact?.company || 'No company'}</p>
                  <p className="text-xs text-slate-500 truncate">{draft.contact?.email}</p>
                  <div className="mt-1"><StatusBadge status={draft.status} /></div>
                </button>
              ))}
              {drafts?.data?.length === 0 && <p className="p-4 text-sm text-slate-400">No drafts for this filter.</p>}
            </div>
            <div className="p-3 border-t border-slate-200">
              {!confirmBulk ? (
                <button onClick={() => setConfirmBulk(true)} className="w-full px-3 py-2 text-sm bg-emerald-600 text-white rounded-md">Bulk approve quality-passed drafts</button>
              ) : (
                <div className="space-y-2">
                  <p className="text-xs text-slate-600">This queues only drafts the reviewer marked approved. It does not send drafts that need revision.</p>
                  <div className="flex gap-2">
                    <button onClick={() => bulk.mutate()} className="flex-1 px-3 py-2 text-sm bg-emerald-600 text-white rounded-md">Confirm</button>
                    <button onClick={() => setConfirmBulk(false)} className="flex-1 px-3 py-2 text-sm border border-slate-300 rounded-md">Cancel</button>
                  </div>
                </div>
              )}
            </div>
          </div>

          {selected && (
            <div className="lg:col-span-3 bg-white border border-slate-200 rounded-xl p-4 space-y-3">
              <div>
                <h2 className="font-semibold text-slate-900">{selected.contact?.first_name} {selected.contact?.last_name}</h2>
                <p className="text-sm text-slate-500">{selected.contact?.email} · {selected.contact?.job_title || 'No title'} · {selected.contact?.company || 'No company'}</p>
              </div>
              <div className="grid grid-cols-2 gap-2 text-xs">
                <div className="p-2 bg-slate-50 rounded-md">Quality score<br /><strong>{selected.quality_score ?? '—'}</strong></div>
                <div className="p-2 bg-slate-50 rounded-md">Research confidence<br /><strong>{research?.confidence || '—'}</strong></div>
              </div>
              {selected.error_message && <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-md p-2">{selected.error_message}</p>}
              <p className="text-sm text-slate-700">{selected.personalisation_summary || research?.research_data?.business_summary || 'No research summary yet.'}</p>
              <ul className="text-xs text-blue-700 space-y-1">
                {(research?.source_urls || selected.source_urls || []).map((url: string) => (
                  <li key={url}><a href={url} target="_blank" rel="noreferrer" className="break-all">{url}</a></li>
                ))}
              </ul>
              <label className="block text-xs text-slate-600">Subject
                <input value={subject} onChange={(e) => setSubject(e.target.value)} className="mt-1 w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
              </label>
              <div className="block text-xs text-slate-600">
                <span>Email</span>
                <div
                  key={`${selected.id}-${selected.updated_at || ''}`}
                  contentEditable
                  suppressContentEditableWarning
                  onInput={(event) => setBody(event.currentTarget.innerHTML)}
                  className="mt-1 min-h-40 w-full px-3 py-2 border border-slate-300 rounded-md bg-white text-sm leading-6 text-slate-800 [&_p]:mb-3 [&_a]:text-blue-700 [&_a]:underline"
                  dangerouslySetInnerHTML={{ __html: selected.email_body || '' }}
                />
              </div>
              {original && (
                <details className="text-xs text-slate-600">
                  <summary>Original AI draft</summary>
                  <p className="mt-2 font-medium">{original.subject}</p>
                  <div
                    className="mt-1 text-sm leading-6 text-slate-800 [&_p]:mb-3"
                    dangerouslySetInnerHTML={{ __html: original.email_body || '' }}
                  />
                </details>
              )}
              <div className="rounded-md border border-slate-200 p-3 space-y-2">
                <div className="flex items-center justify-between gap-2">
                  <span className="text-xs font-medium text-slate-700 inline-flex items-center gap-1.5">
                    <Paperclip className="w-3.5 h-3.5" />
                    Attachments
                  </span>
                  {!['queued', 'sent'].includes(selected.status) && (
                    <label className="inline-flex items-center gap-1.5 px-2.5 py-1 bg-white border border-slate-300 hover:bg-slate-50 rounded text-xs font-medium text-slate-700 cursor-pointer">
                      <Paperclip className="w-3 h-3" />
                      {uploadAttachment.isPending ? 'Uploading...' : 'Attach file'}
                      <input
                        type="file"
                        accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,.png,.jpg,.jpeg,.gif,.webp,.ppt,.pptx"
                        className="hidden"
                        disabled={uploadAttachment.isPending}
                        onChange={(e) => {
                          const file = e.target.files?.[0];
                          if (file) {
                            uploadAttachment.mutate({ draftId: selected.id, file });
                          }
                          e.target.value = '';
                        }}
                      />
                    </label>
                  )}
                </div>
                {((selected.campaign?.attachments?.length || 0) > 0 || (selected.attachments?.length || 0) > 0 || (selected.contact_attachments?.length || 0) > 0) ? (
                  <ul className="space-y-1.5 text-xs">
                    {(selected.campaign?.attachments || []).map((att: any) => (
                      <li key={`c-${att.id}`} className="flex items-center justify-between gap-2 px-2 py-1.5 rounded bg-slate-50 text-slate-700">
                        <div className="flex items-center gap-2.5 min-w-0">
                          <StoredAttachmentThumbnail attachmentId={att.id} name={att.original_name} mimeType={att.mime_type} />
                          <span className="truncate">
                            {att.original_name} <span className="text-slate-400">({(att.size_bytes / 1024).toFixed(1)} KB · Campaign)</span>
                          </span>
                        </div>
                      </li>
                    ))}
                    {(selected.contact_attachments || []).map((att: any) => (
                      <li key={`ct-${att.id}`} className="flex items-center justify-between gap-2 px-2 py-1.5 rounded bg-emerald-50/60 text-slate-700">
                        <div className="flex items-center gap-2.5 min-w-0">
                          <StoredAttachmentThumbnail attachmentId={att.id} name={att.original_name} mimeType={att.mime_type} />
                          <span className="truncate">
                            {att.original_name} <span className="text-slate-400">({(att.size_bytes / 1024).toFixed(1)} KB · Contact)</span>
                          </span>
                        </div>
                        {!['queued', 'sent'].includes(selected.status) && (
                          <button
                            type="button"
                            onClick={() => removeAttachment.mutate(att.id)}
                            className="text-slate-400 hover:text-red-600 p-0.5 shrink-0"
                            title="Remove attachment"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        )}
                      </li>
                    ))}
                    {(selected.attachments || []).map((att: any) => (
                      <li key={`d-${att.id}`} className="flex items-center justify-between gap-2 px-2 py-1.5 rounded bg-blue-50/60 text-slate-700">
                        <div className="flex items-center gap-2.5 min-w-0">
                          <StoredAttachmentThumbnail attachmentId={att.id} name={att.original_name} mimeType={att.mime_type} />
                          <span className="truncate">
                            {att.original_name} <span className="text-slate-400">({(att.size_bytes / 1024).toFixed(1)} KB)</span>
                          </span>
                        </div>
                        {!['queued', 'sent'].includes(selected.status) && (
                          <button
                            type="button"
                            onClick={() => removeAttachment.mutate(att.id)}
                            className="text-slate-400 hover:text-red-600 p-0.5 shrink-0"
                            title="Remove attachment"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        )}
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="text-xs text-slate-400">No files attached.</p>
                )}
              </div>
              <textarea value={feedback} onChange={(e) => setFeedback(e.target.value)} rows={2} placeholder="Regeneration feedback, for example: make this shorter and less promotional." className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
              <div className="grid grid-cols-2 sm:grid-cols-5 gap-2">
                <button onClick={() => save.mutate()} disabled={save.isPending} className="px-3 py-2 text-sm border border-slate-300 rounded-md hover:bg-slate-50">
                  {save.isPending ? 'Saving...' : 'Save Draft'}
                </button>
                <button onClick={() => act.mutate('approve')} disabled={act.isPending} className="px-3 py-2 text-sm bg-emerald-600 text-white rounded-md hover:bg-emerald-700">
                  Approve
                </button>
                <button onClick={() => act.mutate('regenerate')} className="px-3 py-2 text-sm bg-blue-600 text-white rounded-md">Regenerate</button>
                <button onClick={() => act.mutate('reject')} className="px-3 py-2 text-sm border border-red-200 text-red-700 rounded-md">Reject</button>
                <button onClick={() => act.mutate('skip')} className="px-3 py-2 text-sm border border-slate-300 rounded-md">Skip</button>
              </div>
              {selected.recipient?.status && <p className="text-xs text-slate-500">Sending status: {selected.recipient.status}</p>}
            </div>
          )}
        </div>
      )}
    </div>
  );
};
