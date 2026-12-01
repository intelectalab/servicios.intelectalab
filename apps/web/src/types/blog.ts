/** Blog de la landing: artículos (consola y público) y suscriptores del boletín. */
export type BlogStatus = "DRAFT" | "SCHEDULED" | "PUBLISHED";

export interface BlogPostRow {
  id: string;
  slug: string;
  title: string;
  excerpt: string;
  tag: string | null;
  cover_image: string | null;
  cover: string | null;
  author_name: string | null;
  reading_minutes: number;
  status: BlogStatus;
  published_at: string | null;
  updated_at: string;
}

export interface BlogPost extends BlogPostRow {
  body_html: string;
  lock_version: number;
}

export interface PublicBlogPost {
  slug: string;
  title: string;
  excerpt: string;
  tag: string | null;
  cover: string | null;
  author: string | null;
  reading_minutes: number;
  published_at: string;
  body_html?: string;
  related?: PublicBlogPost[];
}

export interface PublicBlogList {
  data: PublicBlogPost[];
  tags: string[];
  total: number;
  last_page: number;
  page: number;
}

export interface NewsletterSubscriber {
  email: string;
  consent_at: string;
  unsubscribed_at: string | null;
  source: string;
  created_at: string;
}

export const BLOG_STATES: Record<BlogStatus, [string, "muted" | "info" | "success"]> = {
  DRAFT: ["Borrador", "muted"],
  SCHEDULED: ["Programado", "info"],
  PUBLISHED: ["Publicado", "success"],
};
