import React, { useEffect, useState } from 'react';
import api from '@/services/api';
import { FileText, X } from 'lucide-react';

const isImageMime = (mime?: string, name?: string) =>
  Boolean(mime?.startsWith('image/') || /\.(png|jpe?g|gif|webp)$/i.test(name || ''));

export const StoredAttachmentThumbnail: React.FC<{
  attachmentId: number;
  name: string;
  mimeType?: string;
}> = ({ attachmentId, name, mimeType }) => {
  const [url, setUrl] = useState<string | null>(null);
  const [zoomed, setZoomed] = useState(false);
  const isImage = isImageMime(mimeType, name);

  useEffect(() => {
    if (!isImage) return;
    let active = true;
    let objectUrl: string | null = null;

    api
      .get(`/campaign-attachments/${attachmentId}`, { responseType: 'blob' })
      .then((res) => {
        if (!active) return;
        objectUrl = URL.createObjectURL(res.data);
        setUrl(objectUrl);
      })
      .catch(() => {
        if (active) setUrl(null);
      });

    return () => {
      active = false;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [attachmentId, isImage]);

  if (!isImage) {
    return (
      <div className="w-10 h-10 rounded border border-slate-200 bg-white flex items-center justify-center shrink-0 text-slate-400">
        <FileText className="w-4 h-4" />
      </div>
    );
  }

  return (
    <>
      <button
        type="button"
        onClick={() => url && setZoomed(true)}
        className="w-12 h-12 rounded border border-slate-200 bg-white overflow-hidden shrink-0 hover:ring-2 hover:ring-blue-500"
        title="Click to preview image"
      >
        {url ? (
          <img src={url} alt={name} className="w-full h-full object-cover" />
        ) : (
          <div className="w-full h-full bg-slate-100 animate-pulse" />
        )}
      </button>
      {zoomed && url && (
        <div
          className="fixed inset-0 z-50 bg-slate-900/70 flex items-center justify-center p-4"
          onClick={() => setZoomed(false)}
        >
          <div
            className="relative max-w-3xl max-h-[85vh] bg-white rounded-xl p-3 shadow-xl"
            onClick={(e) => e.stopPropagation()}
          >
            <button
              type="button"
              onClick={() => setZoomed(false)}
              className="absolute -top-3 -right-3 bg-white border border-slate-200 rounded-full p-1 text-slate-600 hover:text-slate-900 shadow"
              title="Close"
            >
              <X className="w-4 h-4" />
            </button>
            <img src={url} alt={name} className="max-h-[75vh] w-auto rounded object-contain" />
            <p className="mt-2 text-xs text-slate-600 text-center truncate">{name}</p>
          </div>
        </div>
      )}
    </>
  );
};

export const PendingImageThumbnail: React.FC<{ file: File }> = ({ file }) => {
  const [url, setUrl] = useState<string | null>(null);
  const isImage = isImageMime(file.type, file.name);

  useEffect(() => {
    if (!isImage) return;
    const objectUrl = URL.createObjectURL(file);
    setUrl(objectUrl);
    return () => URL.revokeObjectURL(objectUrl);
  }, [file, isImage]);

  if (!isImage || !url) {
    return (
      <div className="w-10 h-10 rounded border border-slate-200 bg-white flex items-center justify-center shrink-0 text-slate-400">
        <FileText className="w-4 h-4" />
      </div>
    );
  }

  return (
    <img
      src={url}
      alt={file.name}
      className="w-12 h-12 rounded border border-slate-200 bg-white object-cover shrink-0"
    />
  );
};
