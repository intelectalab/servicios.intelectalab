import { BlogEditor } from "@/components/superadmin/blog/BlogEditor";

export default async function BlogPostPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  return <BlogEditor id={id} />;
}
