import React, { useRef, useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { toast } from 'sonner';
import { Plus, Upload, Download, Search, Trash2, Pencil } from 'lucide-react';

export const ContactsPage: React.FC = () => {
  const qc = useQueryClient();
  const [search, setSearch] = useState('');
  const [groupFilter, setGroupFilter] = useState('');
  const [showAdd, setShowAdd] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [email, setEmail] = useState('');
  const [firstName, setFirstName] = useState('');
  const [lastName, setLastName] = useState('');
  const [company, setCompany] = useState('');
  const [selectedGroupId, setSelectedGroupId] = useState('');
  const [importReport, setImportReport] = useState<any>(null);
  const [page, setPage] = useState(1);
  const csvInputRef = useRef<HTMLInputElement>(null);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['contacts', search, groupFilter, page],
    queryFn: async () => (await api.get('/contacts', {
      params: {
        search,
        group_id: groupFilter || undefined,
        page,
      },
    })).data,
    placeholderData: keepPreviousData,
  });

  const { data: groups } = useQuery({
    queryKey: ['groups'],
    queryFn: async () => (await api.get('/groups')).data.data,
  });

  const resetForm = () => {
    setShowAdd(false);
    setEditingId(null);
    setEmail('');
    setFirstName('');
    setLastName('');
    setCompany('');
    setSelectedGroupId('');
  };

  const createMutation = useMutation({
    mutationFn: (payload: any) => editingId
      ? api.put(`/contacts/${editingId}`, payload)
      : api.post('/contacts', payload),
    onSuccess: () => {
      toast.success(editingId ? 'Contact updated' : 'Contact added');
      resetForm();
      qc.invalidateQueries({ queryKey: ['contacts'] });
      qc.invalidateQueries({ queryKey: ['groups'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Could not save contact')),
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/contacts/${id}`),
    onSuccess: () => {
      toast.success('Contact deleted');
      qc.invalidateQueries({ queryKey: ['contacts'] });
      qc.invalidateQueries({ queryKey: ['groups'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to delete contact')),
  });

  const handleDownloadSampleCsv = () => {
    const csvRows = [
      ['email', 'first_name', 'last_name', 'company', 'job_title', 'phone', 'website', 'country', 'city'],
      ['alice.johnson@acme-logistics.example', 'Alice', 'Johnson', 'Acme Logistics', 'Operations Manager', '+1-555-0101', 'https://acme-logistics.example', 'United States', 'Austin'],
      ['rahul.mehta@techspark.example', 'Rahul', 'Mehta', 'TechSpark Solutions', 'Head of Engineering', '+91-9876543210', 'https://techspark.example', 'India', 'Bengaluru'],
    ];
    const csvContent = csvRows
      .map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(','))
      .join('\r\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', 'sample-contacts.csv');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
  };

  const handleCsvUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    const formData = new FormData();
    formData.append('file', file);
    if (selectedGroupId) {
      formData.append('group_id', selectedGroupId);
    }
    try {
      const res = await api.post('/contacts/import-csv', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      setImportReport(res.data.report);
      toast.success(`Imported ${res.data.report.imported} contacts`);
      qc.invalidateQueries({ queryKey: ['contacts'] });
      qc.invalidateQueries({ queryKey: ['groups'] });
    } catch (err: any) {
      toast.error(err.response?.data?.message || 'Import failed');
    } finally {
      if (csvInputRef.current) {
        csvInputRef.current.value = '';
      }
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">Contacts</h1>
          <p className="text-sm text-slate-500">Manage recipients, group memberships, and CSV / Excel imports</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={handleDownloadSampleCsv}
            className="inline-flex items-center gap-2 px-4 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-sm font-medium rounded-md"
          >
            <Download className="w-4 h-4" />
            Sample CSV
          </button>
          <label className="inline-flex items-center gap-2 px-4 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-sm font-medium rounded-md cursor-pointer">
            <Upload className="w-4 h-4" />
            Import CSV / Excel
            <input
              ref={csvInputRef}
              type="file"
              accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
              onChange={handleCsvUpload}
              className="hidden"
            />
          </label>
          <button
            onClick={() => {
              if (showAdd && !editingId) {
                resetForm();
                return;
              }
              resetForm();
              setShowAdd(true);
            }}
            className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
          >
            <Plus className="w-4 h-4" />
            Add Contact
          </button>
        </div>
      </div>

      {importReport && (
        <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 text-sm text-blue-900 flex flex-wrap gap-6">
          <span>Total: <strong>{importReport.total_rows}</strong></span>
          <span>Imported: <strong>{importReport.imported}</strong></span>
          <span>Duplicates: <strong>{importReport.duplicates}</strong></span>
          <span>Invalid: <strong>{importReport.invalid_emails}</strong></span>
          <span>Suppressed: <strong>{importReport.suppressed}</strong></span>
        </div>
      )}

      {showAdd && (
        <form
          onSubmit={(e) => {
            e.preventDefault();
            createMutation.mutate({
              email,
              first_name: firstName,
              last_name: lastName,
              company,
              group_ids: selectedGroupId ? [Number(selectedGroupId)] : [],
            });
          }}
          className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm grid grid-cols-1 md:grid-cols-5 gap-4"
        >
          <h2 className="md:col-span-5 text-sm font-semibold text-slate-900">{editingId ? 'Edit contact' : 'Add contact'}</h2>
          <input required type="email" placeholder="Email *" value={email} onChange={(e) => setEmail(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm" />
          <input placeholder="First Name" value={firstName} onChange={(e) => setFirstName(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm" />
          <input placeholder="Last Name" value={lastName} onChange={(e) => setLastName(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm" />
          <input placeholder="Company" value={company} onChange={(e) => setCompany(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm" />
          <select value={selectedGroupId} onChange={(e) => setSelectedGroupId(e.target.value)} className="px-3 py-2 border border-slate-300 rounded-md text-sm">
            <option value="">No Group</option>
            {groups?.map((g: any) => (
              <option key={g.id} value={g.id}>{g.name}</option>
            ))}
          </select>
          <div className="md:col-span-5 flex justify-end gap-2">
            <button type="button" onClick={resetForm} className="px-4 py-2 text-sm text-slate-600">Cancel</button>
            <button type="submit" className="px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-md">{editingId ? 'Update contact' : 'Save Contact'}</button>
          </div>
        </form>
      )}

      <div className="flex flex-col sm:flex-row sm:items-center gap-3">
        <div className="relative flex-1 max-w-sm">
          <Search className="w-4 h-4 absolute left-3 top-2.5 text-slate-400" />
          <input
            value={search}
            onChange={(e) => {
              setSearch(e.target.value);
              setPage(1);
            }}
            placeholder="Search contacts..."
            className="w-full pl-9 pr-3 py-2 bg-white border border-slate-300 rounded-md text-sm"
          />
        </div>
        <select
          aria-label="Filter by group"
          value={groupFilter}
          onChange={(e) => {
            setGroupFilter(e.target.value);
            setPage(1);
          }}
          className="px-3 py-2 bg-white border border-slate-300 rounded-md text-sm text-slate-700 sm:w-56"
        >
          <option value="">All Groups</option>
          <option value="none">No Group</option>
          {groups?.map((g: any) => (
            <option key={g.id} value={String(g.id)}>{g.name}</option>
          ))}
        </select>
      </div>

      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 text-slate-500 border-b border-slate-200">
              <tr>
                <th className="px-6 py-3 font-medium">Name</th>
                <th className="px-6 py-3 font-medium">Email</th>
                <th className="px-6 py-3 font-medium">Company</th>
                <th className="px-6 py-3 font-medium">Groups</th>
                <th className="px-6 py-3 font-medium">Status</th>
                <th className="px-6 py-3 font-medium text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200">
              {isLoading ? (
                <tr><td colSpan={6} className="px-6 py-8 text-center text-slate-400">Loading...</td></tr>
              ) : isError ? (
                <tr>
                  <td colSpan={6} className="px-6 py-8 text-center text-slate-500">
                    Could not load contacts.{' '}
                    <button type="button" onClick={() => refetch()} className="text-blue-600 hover:underline">
                      Retry
                    </button>
                  </td>
                </tr>
              ) : data?.data?.length > 0 ? (
                data.data.map((c: any) => (
                  <tr key={c.id} className="hover:bg-slate-50">
                    <td className="px-6 py-3 font-medium text-slate-900">{c.first_name} {c.last_name}</td>
                    <td className="px-6 py-3 text-slate-600">{c.email}</td>
                    <td className="px-6 py-3 text-slate-600">{c.company || '-'}</td>
                    <td className="px-6 py-3">
                      <div className="flex flex-wrap gap-1">
                        {c.groups?.length > 0 ? (
                          c.groups.map((g: any) => (
                            <span key={g.id} className="px-2 py-0.5 text-xs rounded-full bg-blue-50 text-blue-700 font-medium">
                              {g.name}
                            </span>
                          ))
                        ) : (
                          <span className="text-xs text-slate-400">-</span>
                        )}
                      </div>
                    </td>
                    <td className="px-6 py-3"><StatusBadge status={c.status} /></td>
                    <td className="px-6 py-3 text-right space-x-1">
                      <button
                        onClick={() => {
                          setEditingId(c.id);
                          setEmail(c.email || '');
                          setFirstName(c.first_name || '');
                          setLastName(c.last_name || '');
                          setCompany(c.company || '');
                          setSelectedGroupId(c.groups?.[0]?.id ? String(c.groups[0].id) : '');
                          setShowAdd(true);
                        }}
                        title="Edit contact"
                        className="p-1.5 text-slate-400 hover:text-blue-600"
                      >
                        <Pencil className="w-4 h-4" />
                      </button>
                      <button onClick={() => deleteMutation.mutate(c.id)} title="Delete contact" className="p-1.5 text-slate-400 hover:text-red-600">
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </td>
                  </tr>
                ))
              ) : (
                <tr><td colSpan={6} className="px-6 py-8 text-center text-slate-400">No contacts found.</td></tr>
              )}
            </tbody>
          </table>
        </div>
        {typeof data?.total === 'number' && data.total > 0 && (
          <div className="flex items-center justify-between gap-3 border-t border-slate-200 px-6 py-3 text-sm">
            <span className="text-slate-500">
              {data.from}–{data.to} of {data.total}
            </span>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => setPage((current) => Math.max(1, current - 1))}
                disabled={page <= 1}
                className="px-3 py-1.5 rounded-md border border-slate-300 text-slate-700 disabled:opacity-40"
              >
                Previous
              </button>
              <span className="text-slate-500">
                Page {data.current_page} of {data.last_page}
              </span>
              <button
                type="button"
                onClick={() => setPage((current) => current + 1)}
                disabled={page >= data.last_page}
                className="px-3 py-1.5 rounded-md border border-slate-300 text-slate-700 disabled:opacity-40"
              >
                Next
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
};
