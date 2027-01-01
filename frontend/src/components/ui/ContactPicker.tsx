import React, { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import api from '@/services/api';
import { Check, Search, X } from 'lucide-react';

interface ContactPickerProps {
  selectedIds: number[];
  onChange: (ids: number[]) => void;
}

export const ContactPicker: React.FC<ContactPickerProps> = ({ selectedIds, onChange }) => {
  const [search, setSearch] = useState('');
  const [open, setOpen] = useState(false);

  const { data: contactsData, isLoading } = useQuery({
    queryKey: ['contacts-picker', search],
    queryFn: async () =>
      (
        await api.get('/contacts', {
          params: {
            search: search.trim() || undefined,
            status: 'active',
          },
        })
      ).data,
    enabled: open || selectedIds.length > 0,
  });

  const contacts: any[] = contactsData?.data ?? [];

  const toggleContact = (id: number) => {
    if (selectedIds.includes(id)) {
      onChange(selectedIds.filter((x) => x !== id));
    } else {
      onChange([...selectedIds, id]);
    }
  };

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <label className="block text-xs font-medium text-slate-600">
          Individual Contacts (optional — combine with groups or select specific contacts)
        </label>
        <button
          type="button"
          onClick={() => setOpen((prev) => !prev)}
          className="text-xs font-medium text-blue-600 hover:underline"
        >
          {open ? 'Hide contact list' : `Select contacts (${selectedIds.length} selected)`}
        </button>
      </div>

      {selectedIds.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {selectedIds.map((id) => {
            const c = contacts.find((item) => item.id === id);
            const label = c
              ? [c.first_name, c.last_name].filter(Boolean).join(' ').trim() || c.email
              : `Contact #${id}`;
            return (
              <span
                key={id}
                className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-medium bg-blue-50 text-blue-700 border border-blue-200"
              >
                <span>{label}</span>
                {c?.email && label !== c.email && (
                  <span className="text-blue-500">({c.email})</span>
                )}
                <button
                  type="button"
                  onClick={() => toggleContact(id)}
                  className="text-blue-500 hover:text-blue-800"
                  title="Remove contact"
                >
                  <X className="w-3 h-3" />
                </button>
              </span>
            );
          })}
        </div>
      )}

      {open && (
        <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-2">
          <div className="relative">
            <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search contacts by name, email, or company..."
              className="w-full pl-8 pr-3 py-1.5 bg-white border border-slate-300 rounded-md text-xs focus:outline-none focus:ring-2 focus:ring-blue-500"
            />
          </div>
          <div className="max-h-44 overflow-y-auto divide-y divide-slate-200 rounded-md border border-slate-200 bg-white">
            {isLoading ? (
              <p className="p-3 text-xs text-slate-400 text-center">Loading contacts...</p>
            ) : contacts.length === 0 ? (
              <p className="p-3 text-xs text-slate-400 text-center">No matching active contacts found.</p>
            ) : (
              contacts.map((c: any) => {
                const selected = selectedIds.includes(c.id);
                const fullName = [c.first_name, c.last_name].filter(Boolean).join(' ').trim();
                return (
                  <button
                    type="button"
                    key={c.id}
                    onClick={() => toggleContact(c.id)}
                    className={`w-full px-3 py-2 text-left text-xs flex items-center justify-between gap-2 hover:bg-slate-50 ${
                      selected ? 'bg-blue-50/60' : ''
                    }`}
                  >
                    <div className="min-w-0">
                      <p className="font-medium text-slate-800 truncate">{fullName || c.email}</p>
                      <p className="text-slate-500 truncate">
                        {c.email}
                        {c.company ? ` · ${c.company}` : ''}
                      </p>
                    </div>
                    <span
                      className={`w-4 h-4 rounded border flex items-center justify-center shrink-0 ${
                        selected
                          ? 'bg-blue-600 border-blue-600 text-white'
                          : 'border-slate-300 bg-white'
                      }`}
                    >
                      {selected && <Check className="w-3 h-3" />}
                    </span>
                  </button>
                );
              })
            )}
          </div>
        </div>
      )}
    </div>
  );
};
