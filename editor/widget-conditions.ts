/** A few sidebar controls are wired only inside the wp-admin sidebar
 * container, or by scripts embedded in the original PHP form. Keep the
 * relationship inside this particular dialog and retain hidden values. */
export function widgetConditions(root: HTMLElement, name: string): (() => void) | undefined {
	const input = (selector: string) => root.querySelector<HTMLInputElement>(selector);
	const targets = (selector: string) => Array.from(root.querySelectorAll<HTMLElement>(selector));
	const toggle = (nodes: HTMLElement[], visible: boolean) => {
		for (const node of nodes) {
			node.hidden = !visible;
			if (visible && node.style.display === 'none') node.style.removeProperty('display');
		}
	};
	switch (name) {
		case 'EM_Widget': {
			const choice = input('input[type="checkbox"][name$="[all_events]"]');
			const text = input('input[name$="[all_events_text]"]');
			const section = text?.closest('p');
			if (!choice || !text || !section || section.contains(choice)) return;
			const label = section.querySelector('label');
			if (label?.htmlFor === choice.id && text.id) label.htmlFor = text.id;
			return () => toggle([section], choice.checked);
		}
		case 'Jetpack_Contact_Info_Widget': {
			const choice = input('.jp-contact-info-showmap');
			const fields = targets('.jp-contact-info-admin-map');
			if (choice) return () => toggle(fields, choice.checked);
			return;
		}
		case 'Jetpack_EU_Cookie_Law_Widget': {
			const choice = input('.eu-cookie-law-widget-policy-url input[value="default"]');
			const defaults = targets('.eu-cookie-law-widget-policy-url .notice.default-policy');
			const custom = targets('.eu-cookie-law-widget-policy-url .notice.custom-policy');
			if (choice)
				return () => {
					toggle(defaults, choice.checked);
					toggle(custom, !choice.checked);
				};
			return;
		}
		case 'Jetpack_RSS_Links_Widget': {
			const format = root.querySelector<HTMLSelectElement>('select[name$="[format]"]');
			const image = targets('[id$="-image-settings"]');
			if (format) return () => toggle(image, format.value !== 'text');
			return;
		}
		case 'Milestone_Widget': {
			const elapsed = input('.milestone-type input[value="since"]');
			const message = targets('.milestone-message-wrapper');
			if (elapsed) return () => toggle(message, !elapsed.checked);
			return;
		}
		case 'Jetpack_Twitter_Timeline_Widget': {
			const fixed = input('input[name$="[tweet-display]"][value="fixed"]');
			const height = targets('.jetpack-twitter-timeline-widget-height-container');
			const count = targets('.jetpack-twitter-timeline-widget-tweet-limit-container');
			const scrollbar = input('input[value="noscrollbar"]');
			if (fixed)
				return () => {
					toggle(height, !fixed.checked);
					toggle(count, fixed.checked);
					if (scrollbar) scrollbar.disabled = fixed.checked;
				};
		}
	}
}
