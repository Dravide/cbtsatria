/**
 * Tunggu penyelesaian respons AI, termasuk saat server mengantrekannya ke Redis
 * (`202 Accepted` + `poll_url`) agar worker PHP-FPM bebas selama memanggil AI eksternal.
 */
export async function selesaikanResponsAi<T extends Record<string, unknown>>(
    awal: Response,
    opsi?: {
        intervalMs?: number;
        batasTungguMs?: number;
        signal?: AbortSignal;
    },
): Promise<{ status: number; ok: boolean; data: T }> {
    const intervalMs = opsi?.intervalMs ?? 1200;
    const batasTungguMs = opsi?.batasTungguMs ?? 300_000;
    const signal = opsi?.signal;

    let respons = awal;
    let data = (await respons.json().catch(() => ({}))) as T & {
        status?: string;
        poll_url?: string;
        pesan?: string;
    };

    const mulai = Date.now();

    while (
        !signal?.aborted &&
        respons.status === 202 &&
        typeof data.poll_url === 'string' &&
        data.poll_url !== ''
    ) {
        if (Date.now() - mulai >= batasTungguMs) {
            return {
                status: 408,
                ok: false,
                data: {
                    pesan: 'Permintaan AI terlalu lama diproses di antrean. Silakan coba lagi.',
                } as unknown as T,
            };
        }

        await new Promise<void>((resolve) => {
            const id = window.setTimeout(resolve, intervalMs);
            signal?.addEventListener('abort', () => {
                window.clearTimeout(id);
                resolve();
            }, { once: true });
        });

        if (signal?.aborted) {
            break;
        }

        respons = await fetch(data.poll_url, {
            method: 'GET',
            credentials: 'same-origin',
            signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (respons.status === 419) {
            return { status: 419, ok: false, data: {} as T };
        }

        const berikut = (await respons.json().catch(() => ({}))) as T & {
            status?: string;
            poll_url?: string;
        };

        data = {
            ...berikut,
            poll_url: berikut.poll_url ?? data.poll_url,
        };
    }

    return {
        status: respons.status,
        ok: respons.ok,
        data,
    };
}
