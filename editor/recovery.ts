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
type Failure = 'connection' | 'request';

function failure(error: unknown): Failure {
	const code = (error as { code?: string })?.code;
	return code === 'offline_error' || code === 'fetch_error' ? 'connection' : 'request';
}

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
	private failed?: Failure;
	private onlineRead = false;

	constructor(storage: Storage, original: Layout) {
		this.storage = storage;
		this.original = JSON.stringify(original);
	}

	stop() {
		this.stopped = true;
		clearTimeout(this.timer);
	}

	changed(layout: Layout) {
		return JSON.stringify(layout) !== this.original;
	}

	/** An online notification can only initiate a read. A distinct token,
	 * a changed page or a rejected request still needs an author's choice. */
	async reconnect() {
		if (this.stopped) return;
		if (this.paused || this.busy) {
			// The online event can beat the rejected fetch, or a late form
			// cancellation. Recheck the result once that operation settles.
			this.onlineRead = true;
			return;
		}
		if (this.pending && this.failed === 'connection') await this.load();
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
		this.onlineRead = false;
		this.failed = undefined;
		try {
			const copy = await this.storage.load();
			if (this.stopped) return;
			this.ready = true;
			this.offer = copy;
			if (!copy && this.token) this.confirm('');
			if (
				copy &&
				!copy.stale &&
				(copy.token === this.token || !this.changed(copy.panelsData))
			) {
				// A disconnected editor can still own its previous recovery
				// point. Keep newer edits queued when a fresh read confirms
				// that exact token. A post save that caught up with a queued
				// write likewise needs no choice if the data is identical.
				this.confirm(copy.token);
			}
			this.busy = false;
			if (this.offer) this.showOffer();
			else this.storage.update({ kind: 'idle' });
		} catch (error) {
			this.ready = false;
			this.failed = failure(error);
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
		else {
			if (!this.failed) this.storage.update({ kind: 'idle' });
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
			if (conflict(error)) this.error(error);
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
		if (this.paused || this.busy || this.stopped) return;
		if (this.onlineRead) {
			this.onlineRead = false;
			void this.reconnect();
		}
		if (!this.pending || !this.ready || this.busy || this.failed || this.offer) return;
		const due = this.immediate ? 0 : Math.min(this.first + 30000, this.last + 5000);
		this.timer = setTimeout(() => void this.flush(), Math.max(0, due - Date.now()));
	}

	private error(error: unknown) {
		this.failed = failure(error);
		this.offer = null;
		this.storage.update({ kind: 'error', conflict: conflict(error) });
	}

	private async flush() {
		const layout = this.pending;
		if (!layout || this.stopped || this.paused || this.busy || this.offer) return;
		this.pending = null;
		this.immediate = false;
		this.busy = true;
		try {
			if (!this.changed(layout)) {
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
			this.error(error);
		} finally {
			this.busy = false;
			this.schedule();
		}
	}
}

function conflict(error: unknown) {
	return (error as { data?: { status?: number } })?.data?.status === 409;
}
