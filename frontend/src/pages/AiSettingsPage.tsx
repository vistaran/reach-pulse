import React, { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api from '@/services/api';
import { toast } from 'sonner';

const empty = {
  default_provider: 'deepseek',
  research_provider: 'deepseek',
  writing_provider: 'deepseek',
  review_provider: 'deepseek',
  fallback_provider: '',
  deepseek_model: 'deepseek-chat',
  gemini_model: 'gemini-2.0-flash',
  deepseek_api_key: '',
  gemini_api_key: '',
  firecrawl_base_url: '',
  firecrawl_api_key: '',
  searxng_base_url: '',
  max_search_queries: 3,
  max_pages: 6,
  max_crawl_depth: 2,
  max_content_chars: 12000,
  max_retries: 2,
  max_concurrent_jobs: 3,
  max_tokens: 120000,
  cache_hours: 168,
  cost_limit_usd: 25,
  requests_per_minute: 30,
  company_name: '',
  company_description: '',
  products_and_services: '',
  value_proposition: '',
};

export const AiSettingsPage: React.FC = () => {
  const qc = useQueryClient();
  const [form, setForm] = useState(empty);
  const [probe, setProbe] = useState<string | null>(null);

  const { data } = useQuery({
    queryKey: ['ai-settings'],
    queryFn: async () => (await api.get('/settings/ai')).data.data,
  });

  useEffect(() => {
    if (!data) return;
    setForm((current) => ({
      ...current,
      ...data,
      fallback_provider: data.fallback_provider || '',
      deepseek_api_key: '',
      gemini_api_key: '',
      firecrawl_api_key: '',
    }));
  }, [data]);

  const save = useMutation({
    mutationFn: () => api.put('/settings/ai', {
      ...form,
      fallback_provider: form.fallback_provider || null,
    }),
    onSuccess: () => {
      toast.success('AI settings saved');
      qc.invalidateQueries({ queryKey: ['ai-settings'] });
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Could not save settings'),
  });

  const testConnection = useMutation({
    mutationFn: () => api.post('/settings/ai/test-firecrawl', {
      firecrawl_base_url: form.firecrawl_base_url,
      firecrawl_api_key: form.firecrawl_api_key || undefined,
    }),
    onSuccess: (response) => setProbe(response.data.message),
    onError: (err: any) => setProbe(err.response?.data?.message || 'Connection failed'),
  });

  const set = (key: string, value: string | number) => setForm((current) => ({ ...current, [key]: value }));

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold text-slate-900">AI settings</h1>
        <p className="text-sm text-slate-500">Keys stay on the server. Gemini and SearXNG are used only when configured.</p>
      </div>

      <form
        onSubmit={(event) => {
          event.preventDefault();
          save.mutate();
        }}
        className="bg-white border border-slate-200 rounded-xl p-4 sm:p-6 space-y-4"
      >
        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
          {([
            ['default_provider', 'Default provider'],
            ['research_provider', 'Research provider'],
            ['writing_provider', 'Writing provider'],
            ['review_provider', 'Review provider'],
          ] as const).map(([key, label]) => (
            <label key={key} className="text-xs text-slate-600 space-y-1">
              <span className="font-medium">{label}</span>
              <select value={(form as any)[key]} onChange={(e) => set(key, e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm">
                <option value="deepseek">DeepSeek</option>
                <option value="gemini">Gemini</option>
              </select>
            </label>
          ))}
          <label className="text-xs text-slate-600 space-y-1">
            <span className="font-medium">Fallback provider</span>
            <select value={form.fallback_provider} onChange={(e) => set('fallback_provider', e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm">
              <option value="">None</option>
              <option value="deepseek">DeepSeek</option>
              <option value="gemini">Gemini</option>
            </select>
          </label>
          <label className="text-xs text-slate-600 space-y-1">
            <span className="font-medium">DeepSeek model</span>
            <input value={form.deepseek_model} onChange={(e) => set('deepseek_model', e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          </label>
          <label className="text-xs text-slate-600 space-y-1">
            <span className="font-medium">Gemini model</span>
            <input value={form.gemini_model} onChange={(e) => set('gemini_model', e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          </label>
          <label className="text-xs text-slate-600 space-y-1">
            <span className="font-medium">DeepSeek API key {data?.deepseek_configured ? '(saved)' : ''}</span>
            <input type="password" value={form.deepseek_api_key} onChange={(e) => set('deepseek_api_key', e.target.value)} placeholder="Leave blank to keep the current key" className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          </label>
          <label className="text-xs text-slate-600 space-y-1">
            <span className="font-medium">Gemini API key {data?.gemini_configured ? '(saved)' : ''}</span>
            <input type="password" value={form.gemini_api_key} onChange={(e) => set('gemini_api_key', e.target.value)} placeholder="Optional. Leave blank to keep the current key" className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          </label>
          <label className="text-xs text-slate-600 space-y-1 md:col-span-2">
            <span className="font-medium">Existing Firecrawl base URL</span>
            <input value={form.firecrawl_base_url || ''} onChange={(e) => set('firecrawl_base_url', e.target.value)} placeholder="https://firecrawl.vistaran.com" className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          </label>
          <label className="text-xs text-slate-600 space-y-1 md:col-span-2">
            <span className="font-medium">Firecrawl API key</span>
            <input type="password" value={form.firecrawl_api_key} onChange={(e) => set('firecrawl_api_key', e.target.value)} placeholder="Only if your existing deployment requires a key" className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          </label>
          <label className="text-xs text-slate-600 space-y-1 md:col-span-2">
            <span className="font-medium">SearXNG base URL</span>
            <input value={form.searxng_base_url || ''} onChange={(e) => set('searxng_base_url', e.target.value)} placeholder="Optional. Leave empty to skip search." className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
          </label>
        </div>

        <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
          {[
            ['max_search_queries', 'Max searches'],
            ['max_pages', 'Max pages'],
            ['max_crawl_depth', 'Max depth'],
            ['max_retries', 'Max retries'],
            ['max_concurrent_jobs', 'Concurrent jobs'],
            ['requests_per_minute', 'Requests / minute'],
            ['cache_hours', 'Cache hours'],
            ['cost_limit_usd', 'Cost limit USD'],
            ['max_tokens', 'Max tokens'],
            ['max_content_chars', 'Max content chars'],
          ].map(([key, label]) => (
            <label key={key} className="text-xs text-slate-600 space-y-1">
              <span className="font-medium">{label}</span>
              <input type="number" value={(form as any)[key]} onChange={(e) => set(key, Number(e.target.value))} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
            </label>
          ))}
        </div>

        <label className="block text-xs text-slate-600 space-y-1">
          <span className="font-medium">Our company name</span>
          <input value={form.company_name || ''} onChange={(e) => set('company_name', e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
        </label>
        <label className="block text-xs text-slate-600 space-y-1">
          <span className="font-medium">Company description</span>
          <textarea value={form.company_description || ''} onChange={(e) => set('company_description', e.target.value)} rows={3} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
        </label>
        <label className="block text-xs text-slate-600 space-y-1">
          <span className="font-medium">Products and services</span>
          <textarea value={form.products_and_services || ''} onChange={(e) => set('products_and_services', e.target.value)} rows={3} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
        </label>
        <label className="block text-xs text-slate-600 space-y-1">
          <span className="font-medium">Value proposition</span>
          <textarea value={form.value_proposition || ''} onChange={(e) => set('value_proposition', e.target.value)} rows={3} className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm" />
        </label>

        <div className="flex flex-col sm:flex-row gap-2">
          <button type="submit" disabled={save.isPending} className="px-4 py-2 bg-blue-600 text-white text-sm rounded-md disabled:opacity-60">Save</button>
          <button type="button" onClick={() => testConnection.mutate()} disabled={testConnection.isPending} className="px-4 py-2 border border-slate-300 text-sm rounded-md">
            {testConnection.isPending ? 'Testing Firecrawl...' : 'Test Firecrawl connection'}
          </button>
        </div>
        {probe && <p className="text-sm text-slate-700 bg-slate-50 border border-slate-200 rounded-md p-3">{probe}</p>}
      </form>
    </div>
  );
};
