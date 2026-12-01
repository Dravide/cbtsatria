import { useCallback, useEffect, useRef, useState } from 'react';

export type InfoZoomGambar = {
    url: string;
    alt?: string;
};

/** Ikon kaca pembesar kecil untuk lencana tombol perbesar gambar. */
export function IkonZoom() {
    return (
        <svg
            width="12"
            height="12"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2.2"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
        >
            <circle cx="11" cy="11" r="7" />
            <path d="M21 21l-4.35-4.35" />
            <path d="M11 8v6" />
            <path d="M8 11h6" />
        </svg>
    );
}

const SKALA_MIN = 1;
const SKALA_MAX = 4;
const LANGKAH = 0.5;

function apitSkala(nilai: number): number {
    return Math.min(SKALA_MAX, Math.max(SKALA_MIN, Math.round(nilai * 100) / 100));
}

function jarakSentuh(sentuhan: React.TouchList): number {
    if (sentuhan.length < 2) {
        return 0;
    }

    const dx = sentuhan[0].clientX - sentuhan[1].clientX;
    const dy = sentuhan[0].clientY - sentuhan[1].clientY;

    return Math.hypot(dx, dy);
}

/**
 * Penampil zoom gambar in-app untuk layar ujian siswa.
 * Dipasang di dalam DOM ujian agar tetap berada di dalam container layar penuh (fullscreen).
 */
export function ZoomGambar({
    gambar,
    padaTutup,
}: {
    gambar: InfoZoomGambar | null;
    padaTutup: () => void;
}) {
    const [skala, setSkala] = useState(1);
    const [geser, setGeser] = useState({ x: 0, y: 0 });

    const sedangSeret = useRef(false);
    const sudahBergerak = useRef(false);
    const titikAwal = useRef({ x: 0, y: 0, geserX: 0, geserY: 0 });
    const cubitAwal = useRef<{ jarak: number; skala: number } | null>(null);

    const resetPosisi = useCallback(() => {
        setSkala(1);
        setGeser({ x: 0, y: 0 });
    }, []);

    useEffect(() => {
        resetPosisi();
    }, [gambar?.url, resetPosisi]);

    const ubahSkala = useCallback((baru: number) => {
        const nilai = apitSkala(baru);
        setSkala(nilai);

        if (nilai <= 1) {
            setGeser({ x: 0, y: 0 });
        }
    }, []);

    useEffect(() => {
        if (!gambar) {
            return;
        }

        const dengar = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                padaTutup();
            } else if (e.key === '+' || e.key === '=') {
                e.preventDefault();
                ubahSkala(skala + LANGKAH);
            } else if (e.key === '-') {
                e.preventDefault();
                ubahSkala(skala - LANGKAH);
            } else if (e.key === '0') {
                e.preventDefault();
                resetPosisi();
            }
        };

        document.addEventListener('keydown', dengar);

        return () => document.removeEventListener('keydown', dengar);
    }, [gambar, padaTutup, resetPosisi, skala, ubahSkala]);

    if (!gambar) {
        return null;
    }

    const mulaiSeret = (e: React.PointerEvent<HTMLDivElement>) => {
        if (e.button !== 0 || skala <= 1 || cubitAwal.current !== null) {
            sudahBergerak.current = false;

            return;
        }

        sedangSeret.current = true;
        sudahBergerak.current = false;
        titikAwal.current = {
            x: e.clientX,
            y: e.clientY,
            geserX: geser.x,
            geserY: geser.y,
        };
        e.currentTarget.setPointerCapture(e.pointerId);
    };

    const gerakSeret = (e: React.PointerEvent<HTMLDivElement>) => {
        if (!sedangSeret.current || cubitAwal.current !== null) {
            return;
        }

        const dx = e.clientX - titikAwal.current.x;
        const dy = e.clientY - titikAwal.current.y;

        if (Math.abs(dx) > 4 || Math.abs(dy) > 4) {
            sudahBergerak.current = true;
        }

        setGeser({
            x: titikAwal.current.geserX + dx,
            y: titikAwal.current.geserY + dy,
        });
    };

    const hentiSeret = () => {
        sedangSeret.current = false;
    };

    const mulaiCubit = (e: React.TouchEvent<HTMLDivElement>) => {
        if (e.touches.length === 2) {
            sedangSeret.current = false;
            cubitAwal.current = {
                jarak: jarakSentuh(e.touches),
                skala,
            };
        }
    };

    const gerakCubit = (e: React.TouchEvent<HTMLDivElement>) => {
        if (e.touches.length === 2 && cubitAwal.current && cubitAwal.current.jarak > 0) {
            const rasio = jarakSentuh(e.touches) / cubitAwal.current.jarak;
            ubahSkala(cubitAwal.current.skala * rasio);
        }
    };

    const hentiCubit = (e: React.TouchEvent<HTMLDivElement>) => {
        if (e.touches.length < 2) {
            cubitAwal.current = null;
        }
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label={gambar.alt ?? 'Pratinjau gambar soal'}
            className="fixed inset-0 z-50 flex flex-col bg-black/90 text-white"
        >
            <header className="flex shrink-0 items-center gap-2 border-b border-white/15 bg-black/60 px-3 py-2 backdrop-blur-xs">
                <p className="min-w-0 flex-1 truncate text-xs text-white/80">
                    {gambar.alt ?? 'Gambar soal'}
                </p>

                <div className="flex shrink-0 items-center gap-1">
                    <button
                        type="button"
                        onClick={() => ubahSkala(skala - LANGKAH)}
                        disabled={skala <= SKALA_MIN}
                        aria-label="Perkecil gambar"
                        className="grid size-9 place-items-center rounded-wf border border-white/20 bg-white/10 text-sm font-medium text-white hover:bg-white/20 disabled:opacity-40"
                    >
                        −
                    </button>
                    <button
                        type="button"
                        onClick={resetPosisi}
                        title="Reset ukuran gambar"
                        className="min-w-[3.25rem] rounded-wf border border-white/20 bg-white/10 px-2 py-1.5 text-center font-mono text-xs tabular-nums text-white hover:bg-white/20"
                    >
                        {Math.round(skala * 100)}%
                    </button>
                    <button
                        type="button"
                        onClick={() => ubahSkala(skala + LANGKAH)}
                        disabled={skala >= SKALA_MAX}
                        aria-label="Perbesar gambar"
                        className="grid size-9 place-items-center rounded-wf border border-white/20 bg-white/10 text-sm font-medium text-white hover:bg-white/20 disabled:opacity-40"
                    >
                        +
                    </button>
                    <button
                        type="button"
                        onClick={padaTutup}
                        aria-label="Tutup pratinjau gambar"
                        className="ml-1 inline-flex h-9 items-center gap-1 rounded-wf border border-white/25 bg-white/15 px-3 text-xs font-medium text-white hover:bg-white/25"
                    >
                        <span>&#10005;</span>
                        <span>Tutup</span>
                    </button>
                </div>
            </header>

            <div
                onClick={(e) => {
                    if (e.target === e.currentTarget && !sudahBergerak.current) {
                        padaTutup();
                    }
                }}
                onWheel={(e) => {
                    e.preventDefault();
                    ubahSkala(skala + (e.deltaY < 0 ? 0.25 : -0.25));
                }}
                onPointerDown={mulaiSeret}
                onPointerMove={gerakSeret}
                onPointerUp={hentiSeret}
                onPointerCancel={hentiSeret}
                onTouchStart={mulaiCubit}
                onTouchMove={gerakCubit}
                onTouchEnd={hentiCubit}
                className={
                    'relative flex flex-1 touch-none select-none items-center justify-center overflow-hidden p-4 ' +
                    (skala > 1 ? 'cursor-grab active:cursor-grabbing' : '')
                }
            >
                <img
                    src={gambar.url}
                    alt={gambar.alt ?? 'Gambar soal'}
                    draggable={false}
                    onDoubleClick={(e) => {
                        e.stopPropagation();

                        if (skala > 1) {
                            resetPosisi();
                        } else {
                            ubahSkala(2);
                        }
                    }}
                    style={{
                        transform: `translate3d(${geser.x}px, ${geser.y}px, 0) scale(${skala})`,
                    }}
                    className="max-h-full max-w-full rounded-wf bg-white object-contain transition-transform duration-100 ease-out"
                />
            </div>

            <footer className="shrink-0 border-t border-white/10 bg-black/60 px-3 py-1.5 text-center text-[11px] text-white/65">
                Klik 2× gambar, gulir mouse, atau cubit layar untuk memperbesar · Seret untuk menggeser
            </footer>
        </div>
    );
}
