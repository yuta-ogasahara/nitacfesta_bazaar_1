import type { Metadata } from "next";
import Dashboard from "./dashboard";

// /admin は proxy.ts の Basic 認証で保護されている
export const dynamic = "force-dynamic";
export const metadata: Metadata = { title: "管理画面 | 明石高専祭バザー王投票" };

export default function AdminPage() {
  return (
    <div className="admin">
      <main>
        <h1>管理画面</h1>
        <Dashboard />
      </main>
    </div>
  );
}
