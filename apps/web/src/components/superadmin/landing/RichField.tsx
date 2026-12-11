"use client";

import { EditorContent, useEditor } from "@tiptap/react";
import StarterKit from "@tiptap/starter-kit";
import { Placeholder } from "@tiptap/extensions";
import { Toolbar } from "@/components/superadmin/blog/BlogEditor";
import "@/components/blog/blog-article.css";

/** Texto con formato de una sección (el editor del blog, sin imágenes: para eso está «Texto con imagen»). */
export function RichField({ value, onChange, label }: { value: string; onChange: (html: string) => void; label: string }) {
  const editor = useEditor({
    immediatelyRender: false,
    extensions: [
      StarterKit.configure({ heading: { levels: [2, 3] }, link: { openOnClick: false, autolink: true, HTMLAttributes: { rel: "noopener noreferrer nofollow" } } }),
      Placeholder.configure({ placeholder: "Escribe aquí. Usa los botones de arriba para dar formato." }),
    ],
    content: value,
    editorProps: { attributes: { class: "blog-article min-h-[220px] px-4 py-3 outline-none", "aria-label": label } },
    onUpdate: ({ editor: e }) => onChange(e.isEmpty ? "" : e.getHTML()),
  });

  return (
    <div className="overflow-hidden rounded-[9px] border border-[color:var(--p-field-border)]">
      {editor && <Toolbar editor={editor} busy={false} />}
      <EditorContent editor={editor} />
    </div>
  );
}
