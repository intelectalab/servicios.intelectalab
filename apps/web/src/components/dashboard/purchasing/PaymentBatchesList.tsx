"use client";

import { useEffect, useState } from "react";
import { Download, Eye, Layers } from "lucide-react";
import { apiFetchLater } from "@/lib/api";
import { money, shortDate, stateOf } from "@/lib/commercial";
import { PAYMENT_BATCH_STATES } from "@/lib/purchasing";
import { Btn, Card, Chip, DataTable, Filters, LoadError, Pager, SearchInput, type Column } from "@/components/ui/proto";
import { PaymentBatchDetailModal } from "@/components/dashboard/purchasing/PaymentBatchModals";
import type { PaginatedResponse } from "@/types/customer";
import type { PaymentBatch } from "@/types/purchasing";

type Toast = (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;

const batchKey = (batch: PaymentBatch) => batch.id;

export function PaymentBatchesList({
  toast,
  version,
  onChanged,
}: {
  toast: Toast;
  version: number;
  onChanged: () => void;
}) {
  const [data, setData] = useState<PaginatedResponse<PaymentBatch> | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [selectedBatch, setSelectedBatch] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setLoading(true);
      const params = new URLSearchParams({ page: String(page), per_page: String(perPage) });
      if (search) params.set("search", search);
      if (status) params.set("status", status);

      try {
        const res = await apiFetchLater<PaginatedResponse<PaymentBatch>>(`/v1/payment-batches?${params}`);
        if (!cancelled) {
          setData(res);
          setError("");
        }
      } catch {
        if (!cancelled) setError("No se pudieron cargar los lotes de pago.");
      } finally {
        if (!cancelled) setLoading(false);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [page, perPage, search, status, version]);

  const columns: Column<PaymentBatch>[] = [
    {
      label: "Lote",
      render: (b) => (
        <div>
          <strong className="font-semibold">{b.number}</strong>
          {b.note && <span className="app-muted block truncate text-[11px] max-w-[200px]">{b.note}</span>}
        </div>
      ),
    },
    {
      label: "Fecha de pago",
      render: (b) => <span>{shortDate(b.payment_date)}</span>,
    },
    {
      label: "Cuenta de cargo",
      render: (b) => (
        <div>
          <span className="font-medium">{b.account?.name ?? "—"}</span>
          <span className="app-muted block text-[11px] font-mono">{b.account?.bank_name}</span>
        </div>
      ),
    },
    {
      label: "Formato",
      render: (b) => <Chip tone="neutral">{b.file_format}</Chip>,
    },
    {
      label: "Facturas",
      num: true,
      render: (b) => <span className="tabular-nums">{b.item_count}</span>,
    },
    {
      label: "Total a pagar",
      num: true,
      render: (b) => <strong className="tabular-nums font-semibold">{money(b.total_amount, b.currency)}</strong>,
    },
    {
      label: "Estado",
      render: (b) => {
        const [label, tone] = stateOf(PAYMENT_BATCH_STATES, b.status);
        return <Chip tone={tone}>{label}</Chip>;
      },
    },
    {
      label: "",
      render: (b) => (
        <div className="flex justify-end gap-1">
          <Btn size="sm" variant="ghost" onClick={() => setSelectedBatch(b.id)} title="Ver detalle del lote">
            <Eye size={14} />
          </Btn>
        </div>
      ),
    },
  ];

  return (
    <Card flush>
      <div className="p-3.5">
        <Filters>
          <SearchInput value={search} onChange={(val) => { setSearch(val); setPage(1); }} placeholder="Buscar por número o nota..." />
          <div className="flex flex-wrap gap-1.5">
            {[
              ["", "Todos"],
              ["DRAFT", "Borradores"],
              ["SUBMITTED", "Por aprobar"],
              ["APPROVED", "Aprobados"],
              ["SENT", "Con archivo"],
              ["CONFIRMED", "Pagados"],
            ].map(([st, label]) => (
              <button
                key={st}
                type="button"
                onClick={() => { setStatus(st); setPage(1); }}
                className={`rounded-lg px-2.5 py-1 text-[12px] font-medium transition-colors ${
                  status === st ? "bg-[color:var(--p-accent)] text-white" : "border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] text-[color:var(--app-fg)] hover:bg-[var(--app-surface)]"
                }`}
              >
                {label}
              </button>
            ))}
          </div>
        </Filters>
      </div>

      {error ? (
        <div className="p-4"><LoadError text={error} onRetry={() => setPage(page)} /></div>
      ) : (
        <>
          <DataTable
            tableId="payment-batches"
            cols={columns}
            rows={data?.data ?? []}
            rowKey={batchKey}
            onRowClick={(b) => setSelectedBatch(b.id)}
            loading={loading && !data}
            empty="Aún no se han creado lotes de pago bancarios."
          />
          {data && (
            <Pager
              loading={loading}
              page={data.current_page}
              lastPage={data.last_page}
              total={data.total}
              perPage={data.per_page}
              onPage={setPage}
              onPerPage={(size) => { setPerPage(size); setPage(1); }}
            />
          )}
        </>
      )}

      {selectedBatch && (
        <PaymentBatchDetailModal
          batchId={selectedBatch}
          onClose={() => setSelectedBatch(null)}
          onChanged={() => {
            onChanged();
            setSelectedBatch(null);
          }}
          onRefresh={onChanged}
          toast={toast}
        />
      )}
    </Card>
  );
}
