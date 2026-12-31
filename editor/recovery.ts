import type { Layout } from './layout.ts';
import type { LayoutOrder } from './collections.ts';

export type Receipt = { token: string; modified: number; stale: boolean };
export type Copy = Receipt & { panelsData: Layout; order?: LayoutOrder };
export type RecoveryView =
	| { kind: 'idle' }
	| { kind: 'offer'; copy: Copy; edited: boolean; deleting?: boolean; failed?: boolean }
	| { kind: 'saved'; modified: number }
	| { kind: 'error'; conflict: boolean };

type Storage = {
	load: () => Promise<Copy | null>;
	save: (layout: Layout, token: string) => Promise<Receipt>;
	remove: (token: string) => Promise<void>;
	update: (view: RecoveryView) => void;
	setToken: (token: string) => void;
};
type Pause = 'account' | 'submission';

// Only an applied layout change enters this queue. An unresolved copy blocks
// writes so a late GET or a second tab can never silently overwrite it.
export class Recovery {
	private storage: Storage;
	private original: string;
	private token = '';
	private busy = false;
	private stopped = false;
	private pauses = new Set<Pause>();
	private ready = false;
	private offer: Copy | null = null;
	private pending: Layout | null = null;
	private immediate = false;
	private timer?: ReturnType<typeof setTimeout>;
	private first = 0;
	private last = 0;
	private failed = false;

	constructor(storage: Storage, original: Layout) {
		this.storage = storage;
		this.original = JSON.stringify(original);
	}

	stop() {
		this.stopped = true;
		clearTimeout(this.timer);
	}

	private get paused() {
		return this.pauses.size > 0;
	}

	/** A canceled submission cannot release a pending account check,
	 * nor can a successful login restart writes while a form is leaving. */
	pause(paused: boolean, reason: Pause = 'account') {
		if (this.stopped || this.pauses.has(reason) === paused) return;
		if (paused) this.pauses.add(reason);
		else this.pauses.delete(reason);
		this.schedule();
	}

	async load() {
		if (this.busy || this.stopped || this.paused) return;
		this.busy = true;
		this.failed = false;
		try {
			const copy = await this.storage.load();
			if (this.stopped) return;
			this.ready = true;
			this.offer = copy;
			if (!copy && this.token) this.confirm('');
			if (copy && !copy.stale && JSON.stringify(copy.panelsData) === this.original) {
				// A normal post save may have finished before an in-flight
				// recovery request. No user choice is necessary for identical data.
				this.confirm(copy.token);
			}
			this.busy = false;
			if (this.offer) this.showOffer();
			else this.storage.update({ kind: 'idle' });
		} catch {
			this.ready = false;
			this.failed = true;
			if (!this.stopped && this.pending)
				this.storage.update({ kind: 'error', conflict: false });
		} finally {
			this.busy = false;
			this.schedule();
		}
	}

	change(layout: Layout) {
		if (this.stopped) return;
		// A new edit can arrive after the user stops an outgoing navigation.
		this.pauses.delete('submission');
		this.last = Date.now();
		if (!this.pending) this.first = this.last;
		this.pending = layout;
		if (this.offer) this.showOffer();
		else if (this.failed && !this.ready) void this.load();
		else if (!this.failed) {
			this.storage.update({ kind: 'idle' });
			this.schedule();
		}
	}

	/** Heartbeat may tell the author to exit immediately. Shorten the
	 * debounce only. The per-user token and every pause still apply. */
	expedite() {
		if (this.stopped || !this.pending) return false;
		this.immediate = true;
		this.schedule();
		return true;
	}

	accept(copy: Copy, apply: (layout: Layout) => boolean): boolean {
		if (
			this.stopped ||
			this.paused ||
			this.busy ||
			this.offer !== copy ||
			!apply(copy.panelsData)
		)
			return false;
		// Applying a copy creates a normal, undoable editor change. It is
		// already persisted, so there is no reason to post the same data again.
		this.pending = null;
		this.immediate = false;
		this.confirm(copy.token);
		this.storage.update({ kind: 'saved', modified: copy.modified });
		return true;
	}

	async discard(copy: Copy) {
		if (this.stopped || this.paused || this.busy || this.offer !== copy) return;
		this.busy = true;
		this.showOffer();
		try {
			await this.storage.remove(copy.token);
			if (this.stopped) return;
			this.confirm('');
			this.storage.update({ kind: 'idle' });
		} catch (error) {
			if (this.stopped) return;
			if (conflict(error)) this.error(true);
			else {
				this.busy = false;
				this.showOffer(true);
			}
		} finally {
			this.busy = false;
			this.schedule();
		}
	}

	private showOffer(failed = false) {
		if (this.offer)
			this.storage.update({
				kind: 'offer',
				copy: this.offer,
				edited: !!this.pending,
				deleting: this.busy && this.ready,
				failed,
			});
	}

	private confirm(token: string) {
		this.offer = null;
		this.token = token;
		this.storage.setToken(token);
	}

	private schedule() {
		clearTimeout(this.timer);
		if (
			this.paused ||
			!this.pending ||
			!this.ready ||
			this.busy ||
			this.stopped ||
			this.failed ||
			this.offer
		)
			return;
		const due = this.immediate ? 0 : Math.min(this.first + 30000, this.last + 5000);
		this.timer = setTimeout(() => void this.flush(), Math.max(0, due - Date.now()));
	}

	private error(isConflict: boolean) {
		this.failed = true;
		this.offer = null;
		this.storage.update({ kind: 'error', conflict: isConflict });
	}

	private async flush() {
		const layout = this.pending;
		if (!layout || this.stopped || this.paused || this.busy || this.offer) return;
		this.pending = null;
		this.immediate = false;
		this.busy = true;
		try {
			if (JSON.stringify(layout) === this.original) {
				// Undo to the saved version must not offer the undone work on reload.
				if (this.token) await this.storage.remove(this.token);
				if (this.stopped) return;
				this.confirm('');
				this.storage.update({ kind: 'idle' });
			} else {
				const receipt = await this.storage.save(layout, this.token);
				if (this.stopped) return;
				this.confirm(receipt.token);
				if (!this.pending)
					this.storage.update({ kind: 'saved', modified: receipt.modified });
			}
		} catch (error) {
			if (this.stopped) return;
			// Do not retry automatically. A disconnected request may already
			// have been written under a new token. Check the server copy first.
			this.pending ||= layout;
			this.error(conflict(error));
		} finally {
			this.busy = false;
			this.schedule();
		}
	}
}

function conflict(error: unknown) {
	return (error as { data?: { status?: number } })?.data?.status === 409;
}
