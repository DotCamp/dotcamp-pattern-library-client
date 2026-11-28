/**
 * The two icons the library needs, drawn like @wordpress/icons (24 x 24).
 * Not imported from @wordpress/icons: that package would be bundled into
 * our script and its React peer version clashes with @wordpress/scripts.
 */
import { Path, SVG } from '@wordpress/primitives';

export const lock = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
		<Path d="M17 10h-1.2V7c0-2.1-1.7-3.8-3.8-3.8-2.1 0-3.8 1.7-3.8 3.8v3H7c-.6 0-1 .4-1 1v8c0 .6.4 1 1 1h10c.6 0 1-.4 1-1v-8c0-.6-.4-1-1-1zm-2.8 0H9.8V7c0-1.2 1-2.2 2.2-2.2s2.2 1 2.2 2.2v3z" />
	</SVG>
);

/** Shown on the header button when several products share the library. */
export const library = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
		<Path d="M4 4h7v7H4V4zm1.5 1.5v4h4v-4h-4zM13 4h7v7h-7V4zm1.5 1.5v4h4v-4h-4zM4 13h7v7H4v-7zm1.5 1.5v4h4v-4h-4zM13 13h7v7h-7v-7zm1.5 1.5v4h4v-4h-4z" />
	</SVG>
);
