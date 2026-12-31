import type * as React from 'react';
declare global {
	const wp: {
		element: typeof React & {
			RawHTML: React.ComponentType<{ children?: string }>;
			createPortal: (
				content: React.ReactNode,
				host: HTMLElement,
				key?: string,
			) => React.ReactNode;
			createRoot?: (node: HTMLElement) => {
				render(node: React.ReactNode): void;
				unmount(): void;
			};
			render?: (node: React.ReactNode, target: HTMLElement) => void;
		};
		i18n: {
			__: (message: string, domain?: string) => string;
			_n: (singular: string, plural: string, count: number, domain?: string) => string;
			sprintf: (format: string, ...args: unknown[]) => string;
		};
		apiFetch: (<T>(options: {
			path: string;
			method?: string;
			data?: unknown;
			signal?: AbortSignal;
		}) => Promise<T>) & {
			use?: (handler: import('./block-save.ts').VersionGuard) => void;
		};
		blockEditor: any;
		components: any;
		dom?: {
			focus: { tabbable: { findNext: (target: HTMLElement) => HTMLElement | null } };
		};
		commands?: {
			useCommand: (command: {
				name: string;
				label: string;
				icon: React.ReactElement;
				callback: (context: { close: () => void }) => void;
			}) => void;
		};
		keycodes?: {
			isKeyboardEvent: Record<string, (event: KeyboardEvent, character: string) => boolean>;
		};
		blocks: any;
		coreData?: {
			useEntityProp: (
				kind: string,
				type: string,
				property: string,
			) => [unknown, ...unknown[]];
		};
		autop: { autop: (content: string) => string };
		blockSerializationDefaultParser?: { parse: (value: string) => any[] };
		data: any;
		richText: any;
		media: any;
		domReady: (fn: () => void) => void;
		hooks: any;
		plugins: any;
		editor: any;
		editPost: any;
	};
	namespace JSX {
		type ElementType = React.JSX.ElementType;
		type IntrinsicElements = React.JSX.IntrinsicElements;
		type Element = React.JSX.Element;
		interface ElementChildrenAttribute {
			children: {};
		}
		interface IntrinsicAttributes extends React.Attributes {}
	}
}
export {};
