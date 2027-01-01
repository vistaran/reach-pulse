import React, { useEffect, useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { StoredAttachmentThumbnail } from '@/components/ui/AttachmentPreview';
import { ContactPicker } from '@/components/ui/ContactPicker';
import { toast } from 'sonner';
import {
  AlertTriangle,
  ArrowLeft,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Eye,
  MailOpen,
  MousePointerClick,
  Paperclip,
  Pause,
  Pencil,
  Play,
  RotateCcw,
  Search,
  Send,
  Sparkles,
  Trash2,
  UserCheck,
  Users,
  UserX,
  X,
  XCircle,
} from 'lucide-react';

const ACCEPTED_FILE_TYPES = '.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,.png,.jpg,.jpeg,.gif,.webp,.ppt,.pptx';

const formatBytes = (bytes?: number) => {
  if (!bytes) return '0 KB';
  if (bytes < 1024 * 1024) return `${Math.max(0.1, bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
};

const resolveContactTokens = (content: string, contact: any): string =>
  content.replace(
    /\{\{\s*([a-zA-Z0-9_]+)\s*(?:\|\s*default:\s*["']([^"']*)["'])?\s*\}\}/g,
    (match, key, fallback = '') => {
      if (key === 'unsubscribe_url') return match;
      const val = contact?.[key];
      return val !== undefined && val !== null && String(val).trim() !== '' ? String(val) : fallback;
    }
  );

const keepCaretInsideButton = () => {
  const sel = window.getSelection();
  if (!sel || sel.rangeCount === 0 || !sel.isCollapsed) return;
  const range = sel.getRangeAt(0);
  const node = range.startContainer;
  const offset = range.startOffset;

  let prevAnchor: HTMLAnchorElement | null = null;
  if (node.nodeType === Node.TEXT_NODE && offset === 0 && node.previousSibling?.nodeName === 'A') {
    prevAnchor = node.previousSibling as HTMLAnchorElement;
  } else if (node.nodeType === Node.ELEMENT_NODE && offset > 0) {
    const prev = node.childNodes[offset - 1];
    if (prev?.nodeName === 'A') {
      prevAnchor = prev as HTMLAnchorElement;
    }
  }

  if (prevAnchor && prevAnchor.getAttribute('style')?.includes('background')) {
    const target = prevAnchor.lastChild || prevAnchor;
    const newRange = document.createRange();
    if (target.nodeType === Node.TEXT_NODE) {
      newRange.setStart(target, (target.textContent || '').length);
    } else {
      newRange.setStart(target, target.childNodes.length);
    }
    newRange.collapse(true);
    sel.removeAllRanges();
    sel.addRange(newRange);
  }
};

export const CampaignDetailPage: React.FC = () => {
  const { id } = useParams();
  const qc = useQueryClient();
  const [search, setSearch] = useState('');
  const [attachmentFilter, setAttachmentFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('all');
  const [page, setPage] = useState(1);
  const [showPreview, setShowPreview] = useState(false);
  const [uploadingContactId, setUploadingContactId] = useState<number | null>(null);
  const [uploadingShared, setUploadingShared] = useState(false);

  // Edit modal state
  const [showEditModal, setShowEditModal] = useState(false);
  const [editName, setEditName] = useState('');
  const [editSubject, setEditSubject] = useState('');
  const [editSenderId, setEditSenderId] = useState('');
  const [editGroupIds, setEditGroupIds] = useState<number[]>([]);
  const [editContactIds, setEditContactIds] = useState<number[]>([]);
  const [editCcInput, setEditCcInput] = useState('');
  const [editHtml, setEditHtml] = useState('');
  const [editTab, setEditTab] = useState<'visual' | 'code'>('visual');
  const editVisualRef = useRef<HTMLDivElement>(null);

  // Per-contact email override modal state
  const [editingContact, setEditingContact] = useState<any | null>(null);
  const [contactSubject, setContactSubject] = useState('');
  const [contactHtml, setContactHtml] = useState('');
  const [contactEditTab, setContactEditTab] = useState<'visual' | 'code'>('visual');
  const contactVisualRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (showEditModal && editTab === 'visual' && editVisualRef.current) {
      editVisualRef.current.innerHTML = editHtml;
    }
  }, [showEditModal, editTab]);

  useEffect(() => {
    if (editingContact && contactEditTab === 'visual' && contactVisualRef.current) {
      contactVisualRef.current.innerHTML = contactHtml;
    }
  }, [editingContact?.id, contactEditTab]);

  const { data: campaignRes, isLoading: campaignLoading, isError: campaignError } = useQuery({
    queryKey: ['campaign', id],
    queryFn: async () => (await api.get(`/campaigns/${id}`)).data,
    refetchInterval: (query) => {
      const status = query.state.data?.data?.status;
      return status === 'queued' || status === 'sending' ? 3000 : false;
    },
  });

  const campaign = campaignRes?.data;
  const isEditable = campaign && !['sending', 'completed', 'cancelled'].includes(campaign.status);
  const canLaunch = campaign && ['draft', 'scheduled', 'paused', 'failed'].includes(campaign.status);

  const { data: validationRes } = useQuery({
    queryKey: ['campaign-validate', id],
    queryFn: async () => (await api.post(`/campaigns/${id}/validate`)).data,
    enabled: !!canLaunch,
  });

  const { data: contactsRes, isLoading: contactsLoading } = useQuery({
    queryKey: ['campaign-contacts', id, search, attachmentFilter, statusFilter, page],
    queryFn: async () =>
      (
        await api.get(`/campaigns/${id}/contacts`, {
          params: {
            q: search.trim() || undefined,
            attachment_filter: attachmentFilter !== 'all' ? attachmentFilter : undefined,
            status_filter: statusFilter !== 'all' ? statusFilter : undefined,
            page,
            per_page: 25,
          },
        })
      ).data,
    enabled: !!campaign,
    refetchInterval: campaign?.status === 'queued' || campaign?.status === 'sending' ? 4000 : false,
  });

  const { data: analyticsRes } = useQuery({
    queryKey: ['campaign-details', id],
    queryFn: async () => (await api.get(`/campaigns/${id}/analytics`)).data,
    enabled: !!campaign && !['draft', 'scheduled'].includes(campaign.status),
    refetchInterval: campaign?.status === 'queued' || campaign?.status === 'sending' ? 4000 : false,
  });

  const { data: senders } = useQuery({
    queryKey: ['senders'],
    queryFn: async () => (await api.get('/senders')).data.data,
    enabled: showEditModal,
  });

  const { data: groups } = useQuery({
    queryKey: ['groups'],
    queryFn: async () => (await api.get('/groups')).data.data,
    enabled: showEditModal,
  });

  const invalidateAll = () => {
    qc.invalidateQueries({ queryKey: ['campaign', id] });
    qc.invalidateQueries({ queryKey: ['campaign-validate', id] });
    qc.invalidateQueries({ queryKey: ['campaign-contacts', id] });
    qc.invalidateQueries({ queryKey: ['campaign-details', id] });
    qc.invalidateQueries({ queryKey: ['campaigns'] });
  };

  const openEditModal = () => {
    if (!campaign) return;
    setEditName(campaign.name || '');
    setEditSubject(campaign.subject || '');
    setEditSenderId(String(campaign.sender_identity_id || ''));
    setEditGroupIds(campaign.target_group_ids || []);
    setEditContactIds(campaign.target_contact_ids || []);
    setEditCcInput((campaign.cc_emails || []).join(', '));
    setEditHtml(campaign.html_content || '');
    setEditTab('visual');
    setShowEditModal(true);
  };

  const updateMutation = useMutation({
    mutationFn: (payload: any) => api.put(`/campaigns/${id}`, payload),
    onSuccess: () => {
      toast.success('Campaign updated');
      setShowEditModal(false);
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to update campaign')),
  });

  const launchMutation = useMutation({
    mutationFn: () => api.post(`/campaigns/${id}/launch`),
    onSuccess: () => {
      toast.success('Campaign queued for sending');
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Launch failed')),
  });

  const pauseMutation = useMutation({
    mutationFn: () => api.post(`/campaigns/${id}/pause`),
    onSuccess: () => {
      toast.success('Campaign paused');
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to pause campaign')),
  });

  const retryFailedMutation = useMutation({
    mutationFn: () => api.post(`/campaigns/${id}/retry-failed`),
    onSuccess: (res) => {
      toast.success(res.data?.message || 'Failed recipients queued for retry');
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to retry failed recipients')),
  });

  const toggleExcludeMutation = useMutation({
    mutationFn: (contactId: number) => api.post(`/campaigns/${id}/contacts/${contactId}/toggle-exclude`),
    onSuccess: (res) => {
      toast.success(res.data?.excluded ? 'Contact skipped for this campaign' : 'Contact included in campaign');
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to update contact')),
  });

  const saveContactOverrideMutation = useMutation({
    mutationFn: ({ contactId, subject, html_content }: { contactId: number; subject: string; html_content: string }) =>
      api.put(`/campaigns/${id}/contacts/${contactId}/override`, { subject, html_content }),
    onSuccess: () => {
      toast.success('Custom email saved for contact');
      setEditingContact(null);
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to save custom email')),
  });

  const resetContactOverrideMutation = useMutation({
    mutationFn: (contactId: number) => api.delete(`/campaigns/${id}/contacts/${contactId}/override`),
    onSuccess: () => {
      toast.success('Reverted to default campaign email');
      setEditingContact(null);
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to reset contact email')),
  });

  const openContactEditModal = (c: any) => {
    setEditingContact(c);
    setContactSubject(
      c.has_custom_email
        ? c.custom_subject || campaign?.subject || ''
        : resolveContactTokens(campaign?.subject || '', c)
    );
    setContactHtml(
      c.has_custom_email
        ? c.custom_html || campaign?.html_content || ''
        : resolveContactTokens(campaign?.html_content || '', c)
    );
    setContactEditTab('visual');
  };

  const removeAttachmentMutation = useMutation({
    mutationFn: (attachmentId: number) => api.delete(`/campaign-attachments/${attachmentId}`),
    onSuccess: () => {
      toast.success('Attachment removed');
      invalidateAll();
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to remove attachment')),
  });

  const handleSharedUpload = async (files: FileList | null) => {
    if (!files || files.length === 0 || !id) return;
    setUploadingShared(true);
    try {
      for (const file of Array.from(files)) {
        const formData = new FormData();
        formData.append('file', file);
        await api.post(`/campaigns/${id}/attachments`, formData, {
          headers: { 'Content-Type': 'multipart/form-data' },
        });
      }
      toast.success(files.length > 1 ? 'Shared attachments added' : 'Shared attachment added');
      invalidateAll();
    } catch (err: any) {
      toast.error(apiErrorMessage(err, 'Failed to upload shared attachment'));
    } finally {
      setUploadingShared(false);
    }
  };

  const handleContactUpload = async (contactId: number, files: FileList | null) => {
    if (!files || files.length === 0 || !id) return;
    setUploadingContactId(contactId);
    try {
      for (const file of Array.from(files)) {
        const formData = new FormData();
        formData.append('file', file);
        await api.post(`/campaigns/${id}/contacts/${contactId}/attachments`, formData, {
          headers: { 'Content-Type': 'multipart/form-data' },
        });
      }
      toast.success(files.length > 1 ? 'Attachments added for contact' : 'Attachment added for contact');
      invalidateAll();
    } catch (err: any) {
      toast.error(apiErrorMessage(err, 'Failed to upload attachment'));
    } finally {
      setUploadingContactId(null);
    }
  };

  if (campaignLoading) {
    return <div className="py-12 text-center text-sm text-slate-500">Loading campaign...</div>;
  }

  if (campaignError || !campaign) {
    return (
      <div className="py-12 text-center space-y-3">
        <p className="text-sm text-slate-600">Campaign not found or could not be loaded.</p>
        <Link to="/campaigns" className="inline-flex items-center gap-1.5 text-sm text-blue-600 hover:underline">
          <ArrowLeft className="w-4 h-4" />
          Back to campaigns
        </Link>
      </div>
    );
  }

  const sharedAttachments = campaign.attachments ?? [];
  const contacts = contactsRes?.data ?? [];
  const totalContacts = contactsRes?.total ?? 0;
  const contactAttachmentsCount = contactsRes?.contact_attachments_count ?? 0;
  const currentPage = contactsRes?.current_page ?? 1;
  const lastPage = contactsRes?.last_page ?? 1;
  const hasFailedRecipients = contacts.some((c: any) => c.recipient_status === 'failed');
  const validationErrors: string[] = validationRes?.errors ?? [];
  const validationWarnings: string[] = validationRes?.warnings ?? [];

  return (
    <div className="space-y-4">
      {/* Header */}
      <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
        <div className="space-y-1">
          <Link to="/campaigns" className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 hover:underline">
            <ArrowLeft className="w-3.5 h-3.5" />
            Back to campaigns
          </Link>
          <div className="flex flex-wrap items-center gap-3">
            <h1 className="text-2xl font-semibold text-slate-900">{campaign.name}</h1>
            <StatusBadge status={campaign.status} />
          </div>
          <p className="text-sm text-slate-600">
            Subject: <span className="font-medium text-slate-800">{campaign.subject}</span>
            {campaign.sender_identity && (
              <>
                {' '}· From{' '}
                <span className="font-medium text-slate-800">
                  {campaign.sender_identity.display_name} &lt;{campaign.sender_identity.email}&gt;
                </span>
              </>
            )}
            {campaign.cc_emails?.length > 0 && (
              <>
                {' '}· CC:{' '}
                <span className="font-medium text-slate-800">{campaign.cc_emails.join(', ')}</span>
              </>
            )}
          </p>
          {campaign.pause_reason && (
            <p className="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-md px-3 py-1.5 inline-block mt-1">
              {campaign.pause_reason}
            </p>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {campaign.uses_ai_personalization && (
            <Link
              to={`/campaigns/${campaign.id}/ai`}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 border border-blue-200 bg-blue-50 hover:bg-blue-100 text-blue-700 text-sm font-medium rounded-md"
            >
              <Sparkles className="w-4 h-4" />
              AI Drafts
            </Link>
          )}

          {canLaunch && (
            <button
              type="button"
              onClick={openEditModal}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 text-sm font-medium rounded-md"
            >
              <Pencil className="w-4 h-4" />
              Edit
            </button>
          )}

          {canLaunch && (
            <button
              type="button"
              onClick={() => launchMutation.mutate()}
              disabled={launchMutation.isPending || validationRes?.valid === false}
              className="inline-flex items-center gap-1.5 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50"
            >
              <Play className="w-4 h-4" />
              {launchMutation.isPending
                ? 'Launching...'
                : campaign.status === 'draft' || campaign.status === 'scheduled'
                  ? 'Launch Campaign'
                  : 'Resume Campaign'}
            </button>
          )}

          {['queued', 'sending'].includes(campaign.status) && (
            <button
              type="button"
              onClick={() => pauseMutation.mutate()}
              disabled={pauseMutation.isPending}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 bg-amber-600 hover:bg-amber-700 text-white text-sm font-medium rounded-md disabled:opacity-50"
            >
              <Pause className="w-4 h-4" />
              Pause
            </button>
          )}

          {hasFailedRecipients && !['queued', 'sending', 'cancelled'].includes(campaign.status) && (
            <button
              type="button"
              onClick={() => retryFailedMutation.mutate()}
              disabled={retryFailedMutation.isPending}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md disabled:opacity-50"
            >
              <RotateCcw className="w-4 h-4" />
              Retry Failed
            </button>
          )}
        </div>
      </div>

      {/* Pre-launch Validation Errors & Warnings */}
      {canLaunch && (validationErrors.length > 0 || validationWarnings.length > 0) && (
        <div className="space-y-2">
          {validationErrors.length > 0 && (
            <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-800 space-y-1">
              <p className="font-semibold flex items-center gap-1.5">
                <AlertTriangle className="w-4 h-4 text-red-600 shrink-0" />
                Cannot launch yet:
              </p>
              <ul className="list-disc pl-5 space-y-0.5">
                {validationErrors.map((err, i) => (
                  <li key={i}>{err}</li>
                ))}
              </ul>
            </div>
          )}
          {validationWarnings.length > 0 && (
            <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800 space-y-1">
              <p className="font-semibold flex items-center gap-1.5">
                <AlertTriangle className="w-4 h-4 text-amber-600 shrink-0" />
                Pre-send warnings:
              </p>
              <ul className="list-disc pl-5 space-y-0.5">
                {validationWarnings.map((warn, i) => (
                  <li key={i}>{warn}</li>
                ))}
              </ul>
            </div>
          )}
        </div>
      )}

      {/* Summary Cards */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div className="bg-white px-4 py-3 rounded-lg border border-slate-200 shadow-sm">
          <div className="flex items-center justify-between text-xs font-medium text-slate-500">
            <span>{contactsRes?.mode === 'recipients' ? 'Recipients' : 'Eligible Contacts'}</span>
            <Users className="w-3.5 h-3.5 text-blue-600" />
          </div>
          <div className="mt-1 flex items-baseline gap-2">
            <p className="text-xl font-semibold text-slate-900">
              {canLaunch && typeof validationRes?.eligible_recipients === 'number'
                ? validationRes.eligible_recipients.toLocaleString()
                : totalContacts.toLocaleString()}
            </p>
            <p className="text-xs text-slate-500 truncate">
              {campaign.target_group_ids?.length ? `${campaign.target_group_ids.length} target group(s)` : 'All active opted-in'}
            </p>
          </div>
        </div>

        <div className="bg-white px-4 py-3 rounded-lg border border-slate-200 shadow-sm">
          <div className="flex items-center justify-between text-xs font-medium text-slate-500">
            <span>Shared Attachments</span>
            <Paperclip className="w-3.5 h-3.5 text-indigo-600" />
          </div>
          <div className="mt-1 flex items-baseline gap-2">
            <p className="text-xl font-semibold text-slate-900">{sharedAttachments.length}</p>
            <p className="text-xs text-slate-500 truncate">Sent to every contact</p>
          </div>
        </div>

        <div className="bg-white px-4 py-3 rounded-lg border border-slate-200 shadow-sm">
          <div className="flex items-center justify-between text-xs font-medium text-slate-500">
            <span>Contact Attachments</span>
            <Paperclip className="w-3.5 h-3.5 text-emerald-600" />
          </div>
          <div className="mt-1 flex items-baseline gap-2">
            <p className="text-xl font-semibold text-slate-900">{contactAttachmentsCount}</p>
            <p className="text-xs text-slate-500 truncate">Individual files</p>
          </div>
        </div>

        <div className="bg-white px-4 py-3 rounded-lg border border-slate-200 shadow-sm">
          <div className="flex items-center justify-between text-xs font-medium text-slate-500">
            <span>Sent / Delivered</span>
            <Send className="w-3.5 h-3.5 text-violet-600" />
          </div>
          <div className="mt-1 flex items-baseline gap-2">
            <p className="text-xl font-semibold text-slate-900">
              {campaign.sent_count ?? 0} / {campaign.delivered_count ?? 0}
            </p>
            <p className="text-xs text-slate-500 truncate">
              {analyticsRes?.summary ? `${analyticsRes.summary.unique_opens ?? 0} opens · ${analyticsRes.summary.unique_clicks ?? 0} clicks` : 'Not launched yet'}
            </p>
          </div>
        </div>
      </div>

      {/* Analytics strip when launched */}
      {analyticsRes?.summary && (
        <div className="grid grid-cols-3 md:grid-cols-6 gap-3">
          {[
            { label: 'Delivered', value: analyticsRes.summary.delivered ?? 0, icon: CheckCircle2, color: 'text-emerald-600' },
            { label: 'Unique opens', value: analyticsRes.summary.unique_opens ?? 0, icon: MailOpen, color: 'text-indigo-600' },
            { label: 'Unique clicks', value: analyticsRes.summary.unique_clicks ?? 0, icon: MousePointerClick, color: 'text-violet-600' },
            { label: 'Bounced', value: analyticsRes.summary.bounced ?? 0, icon: XCircle, color: 'text-amber-600' },
            { label: 'Complaints', value: analyticsRes.summary.complaints ?? 0, icon: XCircle, color: 'text-red-600' },
            { label: 'Unsubscribes', value: analyticsRes.summary.unsubscribes ?? 0, icon: Users, color: 'text-slate-600' },
          ].map((item) => {
            const Icon = item.icon;
            return (
              <div key={item.label} className="bg-white p-3 rounded-lg border border-slate-200">
                <div className="flex items-center justify-between text-xs text-slate-500">
                  <span>{item.label}</span>
                  <Icon className={`w-3.5 h-3.5 ${item.color}`} />
                </div>
                <p className="mt-1 text-lg font-semibold text-slate-900">{Number(item.value).toLocaleString()}</p>
              </div>
            );
          })}
        </div>
      )}

      {/* Shared Campaign Attachments */}
      <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="text-sm font-semibold text-slate-900">Shared Campaign Attachments</h2>
            <p className="text-xs text-slate-500">These files are attached to every contact&apos;s email in this campaign (max 20 MB total per email).</p>
          </div>
          {isEditable && (
            <label className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-white border border-slate-300 hover:bg-slate-50 rounded-md text-xs font-medium text-slate-700 cursor-pointer">
              <Paperclip className="w-3.5 h-3.5" />
              {uploadingShared ? 'Uploading...' : 'Add shared file'}
              <input
                type="file"
                multiple
                disabled={uploadingShared}
                accept={ACCEPTED_FILE_TYPES}
                className="hidden"
                onChange={(e) => {
                  handleSharedUpload(e.target.files);
                  e.target.value = '';
                }}
              />
            </label>
          )}
        </div>

        {sharedAttachments.length > 0 ? (
          <div className="flex flex-wrap gap-3">
            {sharedAttachments.map((att: any) => (
              <div
                key={att.id}
                className="flex items-center gap-2.5 px-3 py-2 rounded-lg border border-slate-200 bg-slate-50 text-xs"
              >
                <StoredAttachmentThumbnail attachmentId={att.id} name={att.original_name} mimeType={att.mime_type} />
                <div className="min-w-0 max-w-[180px]">
                  <p className="font-medium text-slate-800 truncate" title={att.original_name}>
                    {att.original_name}
                  </p>
                  <p className="text-slate-400">{formatBytes(att.size_bytes)}</p>
                </div>
                {isEditable && (
                  <button
                    type="button"
                    onClick={() => removeAttachmentMutation.mutate(att.id)}
                    className="p-1 text-slate-400 hover:text-red-600"
                    title="Remove attachment"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </button>
                )}
              </div>
            ))}
          </div>
        ) : (
          <p className="text-xs text-slate-400">No shared attachments. You can attach files to individual contacts below.</p>
        )}
      </div>

      {/* Contacts & Individual Attachments */}
      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div className="px-5 py-4 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <div>
            <h2 className="text-base font-semibold text-slate-900">
              Contacts ({totalContacts})
            </h2>
            <p className="text-xs text-slate-500">
              Attach images or documents to individual contacts, or skip contacts before launching.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <select
              value={statusFilter}
              onChange={(e) => {
                setStatusFilter(e.target.value);
                setPage(1);
              }}
              aria-label="Filter by status"
              className="px-2.5 py-1.5 border border-slate-300 rounded-md text-xs bg-white text-slate-700 focus:outline-none focus:ring-2 focus:ring-blue-500"
            >
              <option value="all">All statuses</option>
              {contactsRes?.mode === 'recipients' ? (
                <>
                  <option value="queued">Queued</option>
                  <option value="sent">Sent</option>
                  <option value="delivered">Delivered</option>
                  <option value="failed">Failed</option>
                  <option value="bounced">Bounced</option>
                  <option value="skipped">Skipped</option>
                </>
              ) : (
                <>
                  <option value="included">Drafted (Included)</option>
                  <option value="skipped">Skipped</option>
                </>
              )}
            </select>

            <select
              value={attachmentFilter}
              onChange={(e) => {
                setAttachmentFilter(e.target.value);
                setPage(1);
              }}
              aria-label="Filter by attachments"
              className="px-2.5 py-1.5 border border-slate-300 rounded-md text-xs bg-white text-slate-700 focus:outline-none focus:ring-2 focus:ring-blue-500"
            >
              <option value="all">All attachments</option>
              <option value="with_attachments">With attachments</option>
              <option value="without_attachments">No attachments</option>
            </select>

            <div className="relative w-full sm:w-64">
              <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
              <input
                type="text"
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  setPage(1);
                }}
                placeholder="Search name, email, or company..."
                className="w-full pl-9 pr-3 py-1.5 border border-slate-300 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
            </div>
          </div>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 text-slate-500 border-b border-slate-200 text-xs uppercase tracking-wider">
              <tr>
                <th className="px-5 py-3 font-medium">Contact</th>
                <th className="px-4 py-3 font-medium">Company</th>
                <th className="px-4 py-3 font-medium">Status</th>
                <th className="px-5 py-3 font-medium">Individual Attachments</th>
                {contactsRes?.mode === 'drafted' && isEditable && (
                  <th className="px-4 py-3 text-right font-medium">Actions</th>
                )}
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200">
              {contactsLoading ? (
                <tr>
                  <td colSpan={5} className="px-5 py-8 text-center text-slate-400">
                    Loading contacts...
                  </td>
                </tr>
              ) : contacts.length === 0 ? (
                <tr>
                  <td colSpan={5} className="px-5 py-8 text-center text-slate-400">
                    {search ? 'No contacts match your search.' : 'No eligible contacts found for this campaign.'}
                  </td>
                </tr>
              ) : (
                contacts.map((c: any) => {
                  const fullName = [c.first_name, c.last_name].filter(Boolean).join(' ').trim();
                  const attachments = c.attachments ?? [];
                  const isUploadingThis = uploadingContactId === c.id;
                  const isExcluded = Boolean(c.is_excluded);

                  return (
                    <tr
                      key={c.recipient_id ?? c.id}
                      className={`align-top transition-opacity ${
                        isExcluded ? 'bg-slate-50/70 opacity-60' : 'hover:bg-slate-50/70'
                      }`}
                    >
                      <td className="px-5 py-3.5">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <p className={`font-medium text-slate-900 ${isExcluded ? 'line-through' : ''}`}>
                            {fullName || c.email}
                          </p>
                          {c.has_custom_email && !isExcluded && (
                            <span className="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                              Custom email
                            </span>
                          )}
                        </div>
                        <p className="text-xs text-slate-500">{c.email}</p>
                      </td>
                      <td className="px-4 py-3.5 text-slate-600 text-xs">
                        <p className="font-medium text-slate-700">{c.company || '-'}</p>
                        {c.job_title && <p className="text-slate-400">{c.job_title}</p>}
                      </td>
                      <td className="px-4 py-3.5">
                        {c.recipient_status ? (
                          <div className="space-y-1">
                            <StatusBadge status={c.recipient_status} />
                            {c.bounce_reason && (
                              <p className="text-xs text-red-600 max-w-[180px] truncate" title={c.bounce_reason}>
                                {c.bounce_reason}
                              </p>
                            )}
                          </div>
                        ) : isExcluded ? (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                            Skipped
                          </span>
                        ) : (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-700">
                            Drafted
                          </span>
                        )}
                      </td>
                      <td className="px-5 py-3.5">
                        <div className="flex flex-wrap items-center gap-2">
                          {attachments.map((att: any) => (
                            <div
                              key={att.id}
                              className="inline-flex items-center gap-2 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs shadow-2xs"
                            >
                              <StoredAttachmentThumbnail
                                attachmentId={att.id}
                                name={att.original_name}
                                mimeType={att.mime_type}
                              />
                              <div className="min-w-0 max-w-[150px]">
                                <p className="font-medium text-slate-800 truncate" title={att.original_name}>
                                  {att.original_name}
                                </p>
                                <p className="text-[11px] text-slate-400">{formatBytes(att.size_bytes)}</p>
                              </div>
                              {isEditable && (
                                <button
                                  type="button"
                                  onClick={() => removeAttachmentMutation.mutate(att.id)}
                                  className="p-0.5 text-slate-400 hover:text-red-600"
                                  title="Remove attachment"
                                >
                                  <Trash2 className="w-3.5 h-3.5" />
                                </button>
                              )}
                            </div>
                          ))}

                          {isEditable && c.id && !isExcluded && (
                            <label
                              className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md border text-xs font-medium cursor-pointer transition-colors ${
                                isUploadingThis
                                  ? 'bg-slate-100 border-slate-200 text-slate-400 cursor-wait'
                                  : 'bg-blue-50 border-blue-200 text-blue-700 hover:bg-blue-100'
                              }`}
                            >
                              <Paperclip className="w-3.5 h-3.5" />
                              {isUploadingThis ? 'Uploading...' : attachments.length > 0 ? 'Add more' : 'Attach'}
                              <input
                                type="file"
                                multiple
                                disabled={isUploadingThis}
                                accept={ACCEPTED_FILE_TYPES}
                                className="hidden"
                                onChange={(e) => {
                                  handleContactUpload(c.id, e.target.files);
                                  e.target.value = '';
                                }}
                              />
                            </label>
                          )}

                          {(!isEditable || isExcluded) && attachments.length === 0 && (
                            <span className="text-xs text-slate-400">None</span>
                          )}
                        </div>
                      </td>
                      {contactsRes?.mode === 'drafted' && isEditable && (
                        <td className="px-4 py-3.5 text-right whitespace-nowrap space-x-1.5">
                          {!isExcluded && (
                            <button
                              type="button"
                              onClick={() => openContactEditModal(c)}
                              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-md border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 text-xs font-medium"
                              title="Customize email subject & body for this contact"
                            >
                              <Pencil className="w-3 h-3" />
                              Edit Email
                            </button>
                          )}
                          <button
                            type="button"
                            onClick={() => toggleExcludeMutation.mutate(c.id)}
                            disabled={toggleExcludeMutation.isPending}
                            className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-md border text-xs font-medium ${
                              isExcluded
                                ? 'bg-white border-emerald-300 text-emerald-700 hover:bg-emerald-50'
                                : 'bg-white border-slate-200 text-slate-600 hover:text-amber-700 hover:border-amber-300 hover:bg-amber-50'
                            }`}
                            title={isExcluded ? 'Include contact in campaign' : 'Skip contact for this campaign'}
                          >
                            {isExcluded ? (
                              <>
                                <UserCheck className="w-3.5 h-3.5" />
                                Include
                              </>
                            ) : (
                              <>
                                <UserX className="w-3.5 h-3.5" />
                                Skip
                              </>
                            )}
                          </button>
                        </td>
                      )}
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        {lastPage > 1 && (
          <div className="px-5 py-3 border-t border-slate-200 flex items-center justify-between text-xs text-slate-600">
            <span>
              Page {currentPage} of {lastPage} ({totalContacts} total)
            </span>
            <div className="flex items-center gap-2">
              <button
                type="button"
                disabled={currentPage <= 1}
                onClick={() => setPage((p) => Math.max(1, p - 1))}
                className="inline-flex items-center gap-1 px-2.5 py-1 border border-slate-300 rounded hover:bg-slate-50 disabled:opacity-40"
              >
                <ChevronLeft className="w-3.5 h-3.5" />
                Prev
              </button>
              <button
                type="button"
                disabled={currentPage >= lastPage}
                onClick={() => setPage((p) => Math.min(lastPage, p + 1))}
                className="inline-flex items-center gap-1 px-2.5 py-1 border border-slate-300 rounded hover:bg-slate-50 disabled:opacity-40"
              >
                Next
                <ChevronRight className="w-3.5 h-3.5" />
              </button>
            </div>
          </div>
        )}
      </div>

      {/* Collapsible Email Preview */}
      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <button
          type="button"
          onClick={() => setShowPreview((prev) => !prev)}
          className="w-full px-5 py-3.5 flex items-center justify-between text-left hover:bg-slate-50"
        >
          <span className="inline-flex items-center gap-2 text-sm font-semibold text-slate-900">
            <Eye className="w-4 h-4 text-slate-500" />
            Email Content Preview
          </span>
          <span className="text-xs text-blue-600 font-medium">{showPreview ? 'Hide' : 'Show'}</span>
        </button>
        {showPreview && (
          <div className="p-5 border-t border-slate-200 space-y-3">
            <p className="text-xs text-slate-500">
              Subject: <span className="font-medium text-slate-800">{campaign.subject}</span>
            </p>
            <iframe
              title="Campaign email preview"
              sandbox=""
              srcDoc={campaign.html_content}
              className="w-full h-[420px] border border-slate-200 rounded-md bg-white"
            />
          </div>
        )}
      </div>

      {/* Edit Campaign Modal */}
      {showEditModal && (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
          <form
            onSubmit={(e) => {
              e.preventDefault();
              updateMutation.mutate({
                name: editName,
                subject: editSubject,
                sender_identity_id: Number(editSenderId),
                target_group_ids: editGroupIds,
                target_contact_ids: editContactIds,
                cc_emails: editCcInput
                  .split(',')
                  .map((e) => e.trim())
                  .filter(Boolean),
                html_content: editHtml,
              });
            }}
            className="bg-white rounded-xl max-w-3xl w-full max-h-[90vh] flex flex-col overflow-hidden shadow-xl"
          >
            <div className="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
              <h3 className="text-base font-semibold text-slate-900">Edit Campaign</h3>
              <button type="button" onClick={() => setShowEditModal(false)} className="text-slate-400 hover:text-slate-700">
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-6 overflow-y-auto space-y-4">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                <label className="block text-xs font-medium text-slate-700 space-y-1">
                  <span>Campaign Name *</span>
                  <input
                    required
                    value={editName}
                    onChange={(e) => setEditName(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                  />
                </label>
                <label className="block text-xs font-medium text-slate-700 space-y-1">
                  <span>Sender Identity *</span>
                  <select
                    required
                    value={editSenderId}
                    onChange={(e) => setEditSenderId(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                  >
                    <option value="">Select Sender Identity</option>
                    {senders?.map((s: any) => (
                      <option key={s.id} value={s.id}>
                        {s.display_name} &lt;{s.email}&gt;
                      </option>
                    ))}
                  </select>
                </label>
              </div>

              <div>
                <label className="block text-xs font-medium text-slate-700 mb-1.5">
                  Target Contact Groups (leave groups & contacts empty for all active contacts)
                </label>
                <div className="flex flex-wrap gap-2">
                  {groups?.map((g: any) => {
                    const active = editGroupIds.includes(g.id);
                    return (
                      <button
                        type="button"
                        key={g.id}
                        onClick={() =>
                          setEditGroupIds((prev) =>
                            prev.includes(g.id) ? prev.filter((x) => x !== g.id) : [...prev, g.id]
                          )
                        }
                        className={`px-3 py-1 rounded-full text-xs font-medium border transition-colors ${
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

              <ContactPicker selectedIds={editContactIds} onChange={setEditContactIds} />

              <label className="block text-xs font-medium text-slate-700 space-y-1">
                <span>CC Emails (optional, comma-separated)</span>
                <input
                  type="text"
                  placeholder="e.g. manager@company.com, team@company.com"
                  value={editCcInput}
                  onChange={(e) => setEditCcInput(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                />
              </label>

              <label className="block text-xs font-medium text-slate-700 space-y-1">
                <span>Subject Line *</span>
                <input
                  required
                  value={editSubject}
                  onChange={(e) => setEditSubject(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                />
              </label>

              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-medium text-slate-700">Email Content * <span className="font-normal text-slate-400">(click text to edit directly)</span></span>
                  <div className="inline-flex rounded-md border border-slate-300 bg-white p-0.5 text-xs font-medium">
                    <button
                      type="button"
                      onClick={() => setEditTab('visual')}
                      className={`px-2.5 py-1 rounded ${editTab === 'visual' ? 'bg-blue-600 text-white' : 'text-slate-600'}`}
                    >
                      Visual Editor
                    </button>
                    <button
                      type="button"
                      onClick={() => setEditTab('code')}
                      className={`px-2.5 py-1 rounded ${editTab === 'code' ? 'bg-blue-600 text-white' : 'text-slate-600'}`}
                    >
                      HTML Code
                    </button>
                  </div>
                </div>
                {editTab === 'visual' ? (
                  <div
                    ref={editVisualRef}
                    contentEditable
                    suppressContentEditableWarning
                    onBeforeInput={keepCaretInsideButton}
                    onInput={(e) => setEditHtml(e.currentTarget.innerHTML)}
                    className="w-full min-h-[260px] max-h-[360px] overflow-y-auto p-3 border border-slate-300 rounded-md bg-white text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                ) : (
                  <textarea
                    required
                    rows={10}
                    value={editHtml}
                    onChange={(e) => setEditHtml(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm font-mono"
                  />
                )}
              </div>
            </div>

            <div className="px-6 py-3 border-t border-slate-200 flex justify-end gap-2 bg-slate-50">
              <button
                type="button"
                onClick={() => setShowEditModal(false)}
                className="px-4 py-2 text-sm text-slate-600 hover:text-slate-900"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={updateMutation.isPending}
                className="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md disabled:opacity-50"
              >
                {updateMutation.isPending ? 'Saving...' : 'Save Changes'}
              </button>
            </div>
          </form>
        </div>
      )}

      {/* Per-Contact Email Override Modal */}
      {editingContact && (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
          <form
            onSubmit={(e) => {
              e.preventDefault();
              saveContactOverrideMutation.mutate({
                contactId: editingContact.id,
                subject: contactSubject,
                html_content: contactHtml,
              });
            }}
            className="bg-white rounded-xl max-w-3xl w-full max-h-[90vh] flex flex-col overflow-hidden shadow-xl"
          >
            <div className="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
              <div>
                <h3 className="text-base font-semibold text-slate-900">
                  Customize Email for {[editingContact.first_name, editingContact.last_name].filter(Boolean).join(' ') || editingContact.email}
                </h3>
                <p className="text-xs text-slate-500">{editingContact.email}</p>
              </div>
              <button type="button" onClick={() => setEditingContact(null)} className="text-slate-400 hover:text-slate-700">
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-6 overflow-y-auto space-y-4">
              <label className="block text-xs font-medium text-slate-700 space-y-1">
                <span>Subject Line *</span>
                <input
                  required
                  value={contactSubject}
                  onChange={(e) => setContactSubject(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                />
              </label>

              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-medium text-slate-700">Email Content * <span className="font-normal text-slate-400">(click text to edit directly)</span></span>
                  <div className="inline-flex rounded-md border border-slate-300 bg-white p-0.5 text-xs font-medium">
                    <button
                      type="button"
                      onClick={() => setContactEditTab('visual')}
                      className={`px-2.5 py-1 rounded ${contactEditTab === 'visual' ? 'bg-blue-600 text-white' : 'text-slate-600'}`}
                    >
                      Visual Editor
                    </button>
                    <button
                      type="button"
                      onClick={() => setContactEditTab('code')}
                      className={`px-2.5 py-1 rounded ${contactEditTab === 'code' ? 'bg-blue-600 text-white' : 'text-slate-600'}`}
                    >
                      HTML Code
                    </button>
                  </div>
                </div>
                {contactEditTab === 'visual' ? (
                  <div
                    ref={contactVisualRef}
                    contentEditable
                    suppressContentEditableWarning
                    onBeforeInput={keepCaretInsideButton}
                    onInput={(e) => setContactHtml(e.currentTarget.innerHTML)}
                    className="w-full min-h-[280px] max-h-[380px] overflow-y-auto p-3 border border-slate-300 rounded-md bg-white text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                ) : (
                  <textarea
                    required
                    rows={12}
                    value={contactHtml}
                    onChange={(e) => setContactHtml(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm font-mono"
                  />
                )}
              </div>
            </div>

            <div className="px-6 py-3 border-t border-slate-200 flex items-center justify-between gap-2 bg-slate-50">
              <div>
                {editingContact.has_custom_email && (
                  <button
                    type="button"
                    onClick={() => resetContactOverrideMutation.mutate(editingContact.id)}
                    disabled={resetContactOverrideMutation.isPending}
                    className="px-3 py-2 text-xs font-medium text-amber-700 hover:bg-amber-50 border border-amber-200 rounded-md disabled:opacity-50"
                  >
                    {resetContactOverrideMutation.isPending ? 'Resetting...' : 'Reset to Default'}
                  </button>
                )}
              </div>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={() => setEditingContact(null)}
                  className="px-4 py-2 text-sm text-slate-600 hover:text-slate-900"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={saveContactOverrideMutation.isPending}
                  className="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md disabled:opacity-50"
                >
                  {saveContactOverrideMutation.isPending ? 'Saving...' : 'Save for Contact'}
                </button>
              </div>
            </div>
          </form>
        </div>
      )}
    </div>
  );
};
