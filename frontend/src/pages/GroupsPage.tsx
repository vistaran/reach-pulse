import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { QueryError } from '@/components/ui/QueryError';
import { toast } from 'sonner';
import { Plus, Trash2, Users, UserPlus, X } from 'lucide-react';

export const GroupsPage: React.FC = () => {
  const qc = useQueryClient();
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [activeGroup, setActiveGroup] = useState<any>(null);
  const [selectedContactId, setSelectedContactId] = useState('');
  const [memberSearch, setMemberSearch] = useState('');

  const { data, isError, refetch } = useQuery({
    queryKey: ['groups'],
    queryFn: async () => (await api.get('/groups')).data.data,
  });

  const { data: allContacts } = useQuery({
    queryKey: ['contacts-picker', memberSearch],
    queryFn: async () => (await api.get('/contacts', { params: { search: memberSearch } })).data.data,
    enabled: !!activeGroup,
  });

  const { data: groupMembers } = useQuery({
    queryKey: ['group-members', activeGroup?.id],
    queryFn: async () => (await api.get(`/groups/${activeGroup.id}/contacts`)).data.data,
    enabled: !!activeGroup,
  });

  const createMutation = useMutation({
    mutationFn: (payload: any) => api.post('/groups', payload),
    onSuccess: () => {
      toast.success('Group created');
      setName('');
      setDescription('');
      qc.invalidateQueries({ queryKey: ['groups'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to create group')),
  });

  const addMemberMutation = useMutation({
    mutationFn: ({ groupId, contactId }: { groupId: number; contactId: number }) =>
      api.post(`/groups/${groupId}/contacts`, { contact_ids: [contactId] }),
    onSuccess: () => {
      toast.success('Contact added to group');
      setSelectedContactId('');
      qc.invalidateQueries({ queryKey: ['group-members', activeGroup?.id] });
      qc.invalidateQueries({ queryKey: ['groups'] });
      qc.invalidateQueries({ queryKey: ['contacts'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to add contact to group')),
  });

  const removeMemberMutation = useMutation({
    mutationFn: ({ groupId, contactId }: { groupId: number; contactId: number }) =>
      api.delete(`/groups/${groupId}/contacts/${contactId}`),
    onSuccess: () => {
      toast.success('Contact removed from group');
      qc.invalidateQueries({ queryKey: ['group-members', activeGroup?.id] });
      qc.invalidateQueries({ queryKey: ['groups'] });
      qc.invalidateQueries({ queryKey: ['contacts'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to remove contact from group')),
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/groups/${id}`),
    onSuccess: () => {
      toast.success('Group deleted');
      qc.invalidateQueries({ queryKey: ['groups'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to delete group')),
  });

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold text-slate-900">Contact Groups</h1>
        <p className="text-sm text-slate-500">Organize contacts into targeted outreach lists</p>
      </div>

      <form
        onSubmit={(e) => {
          e.preventDefault();
          createMutation.mutate({ name, description });
        }}
        className="bg-white p-5 rounded-xl border border-slate-200 shadow-sm flex flex-col sm:flex-row gap-3"
      >
        <input
          required
          placeholder="Group name (e.g. US Leads)"
          value={name}
          onChange={(e) => setName(e.target.value)}
          className="flex-1 px-3 py-2 border border-slate-300 rounded-md text-sm"
        />
        <input
          placeholder="Description (optional)"
          value={description}
          onChange={(e) => setDescription(e.target.value)}
          className="flex-1 px-3 py-2 border border-slate-300 rounded-md text-sm"
        />
        <button type="submit" className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-md">
          <Plus className="w-4 h-4" /> Create Group
        </button>
      </form>

      {isError ? (
        <QueryError message="Could not load groups." onRetry={() => refetch()} />
      ) : (
      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        {data?.map((g: any) => (
          <div key={g.id} className="bg-white p-5 rounded-xl border border-slate-200 shadow-sm flex flex-col justify-between gap-4">
            <div className="flex items-start justify-between">
              <div>
                <h3 className="font-semibold text-slate-900">{g.name}</h3>
                <p className="text-xs text-slate-500 mt-1">{g.description || 'No description'}</p>
              </div>
              <button onClick={() => deleteMutation.mutate(g.id)} className="text-slate-400 hover:text-red-600">
                <Trash2 className="w-4 h-4" />
              </button>
            </div>
            <div className="flex items-center justify-between pt-3 border-t border-slate-100">
              <div className="inline-flex items-center gap-1.5 text-xs font-medium text-blue-700 bg-blue-50 px-2.5 py-1 rounded-full">
                <Users className="w-3.5 h-3.5" />
                {g.contacts_count ?? 0} contacts
              </div>
              <button
                onClick={() => {
                  setMemberSearch('');
                  setSelectedContactId('');
                  setActiveGroup(g);
                }}
                className="inline-flex items-center gap-1 text-xs font-medium text-slate-700 hover:text-blue-600"
              >
                <UserPlus className="w-3.5 h-3.5" />
                Manage Members
              </button>
            </div>
          </div>
        ))}
      </div>
      )}

      {activeGroup && (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
          <div className="bg-white rounded-xl max-w-lg w-full p-6 space-y-4 shadow-lg">
            <div className="flex items-center justify-between border-b border-slate-200 pb-3">
              <div>
                <h3 className="font-semibold text-slate-900">{activeGroup.name} - Members</h3>
                <p className="text-xs text-slate-500">Add or remove contacts in this group</p>
              </div>
              <button onClick={() => setActiveGroup(null)} className="text-slate-400 hover:text-slate-700">
                <X className="w-5 h-5" />
              </button>
            </div>

            <form
              onSubmit={(e) => {
                e.preventDefault();
                if (!selectedContactId) return;
                addMemberMutation.mutate({ groupId: activeGroup.id, contactId: Number(selectedContactId) });
              }}
              className="flex flex-col gap-2"
            >
              <input
                value={memberSearch}
                onChange={(e) => {
                  setMemberSearch(e.target.value);
                  setSelectedContactId('');
                }}
                placeholder="Search contacts to add..."
                className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
              />
              <div className="flex gap-2">
              <select
                value={selectedContactId}
                onChange={(e) => setSelectedContactId(e.target.value)}
                className="flex-1 px-3 py-2 border border-slate-300 rounded-md text-sm"
              >
                <option value="">Select a contact to add...</option>
                {allContacts?.map((c: any) => (
                  <option key={c.id} value={c.id}>
                    {c.first_name} {c.last_name} ({c.email})
                  </option>
                ))}
              </select>
              <button type="submit" className="px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-md">
                Add
              </button>
              </div>
            </form>

            <div className="max-h-64 overflow-y-auto divide-y divide-slate-100 border border-slate-200 rounded-lg">
              {groupMembers?.length > 0 ? (
                groupMembers.map((m: any) => (
                  <div key={m.id} className="px-4 py-2.5 flex items-center justify-between text-sm">
                    <div>
                      <p className="font-medium text-slate-900">{m.first_name} {m.last_name}</p>
                      <p className="text-xs text-slate-500">{m.email}</p>
                    </div>
                    <button
                      onClick={() => removeMemberMutation.mutate({ groupId: activeGroup.id, contactId: m.id })}
                      className="text-xs text-red-600 hover:underline"
                    >
                      Remove
                    </button>
                  </div>
                ))
              ) : (
                <p className="p-4 text-center text-xs text-slate-400">No contacts in this group yet.</p>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
