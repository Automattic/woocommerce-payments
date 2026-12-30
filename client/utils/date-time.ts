/**
 * External dependencies
 */
import { date as formatDate, dateI18n } from '@wordpress/date';
import moment from 'moment';

type DateTimeFormat = string | null;

interface FormatDateTimeOptions {
	/** Whether to include time in the formatted string (defaults to true) */
	includeTime?: boolean;
	/** Whether to name the timezone after the time, for a time that someone has to act by (defaults to false) */
	includeTimezone?: boolean;
	/** Separator between date and time (defaults to ' / ') */
	separator?: string;
	/** Custom format to use instead of WordPress settings */
	customFormat?: DateTimeFormat;
	/** Timezone string (e.g., 'UTC', 'America/New_York'). If undefined, uses site default */
	timezone?: string;
}

/**
 * Names the timezone of a date: its abbreviation at that moment, such as "EST", or its offset from UTC, such as "UTC-3" or
 * "UTC+5:30", when it has none in letters.
 *
 * @param utcDateTime - ISO date time string, in UTC
 * @param timezone    - Timezone string. If undefined, uses site default
 */
const getTimezoneLabel = ( utcDateTime: string, timezone?: string ): string => {
	// Not translated, because some languages have digits of their own.
	const abbreviation = formatDate( 'T', utcDateTime, timezone );

	// A site with an offset in place of a timezone gives "UTC" here, so that one needs a look at the offset.
	if ( /^[a-z]+$/i.test( abbreviation ) && abbreviation !== 'UTC' ) {
		return abbreviation;
	}

	const offset = formatDate( 'P', utcDateTime, timezone );

	return offset === '+00:00'
		? 'UTC'
		: `UTC${ offset.replace( /^([+-])0/, '$1' ).replace( ':00', '' ) }`;
};

/**
 * Adds the name of the timezone to a format, at its end or in place of the timezone that a site has in its own time format.
 *
 * @param format      - PHP date format
 * @param utcDateTime - ISO date time string, in UTC
 * @param timezone    - Timezone string. If undefined, uses site default
 */
const addTimezone = (
	format: string,
	utcDateTime: string,
	timezone?: string
): string => {
	const label = getTimezoneLabel( utcDateTime, timezone ).replace(
		/./g,
		'\\$&'
	);
	const replaced = format.replace( /\\.|[eOPTZ]/g, ( part ) =>
		part.startsWith( '\\' ) ? part : label
	);

	return replaced === format ? `${ format } ${ label }` : replaced;
};

/**
 * Formats a date/time string in YYYY-MM-DD HH:MM:SS format according to WordPress settings.
 * The input date string is converted to UTC for consistent handling across timezones.
 *
 * @param dateTimeStr - Date time string in YYYY-MM-DD HH:MM:SS format
 * @param options     - Formatting options
 */
export function formatDateTimeFromString(
	dateTimeStr: string,
	options: FormatDateTimeOptions = {}
): string {
	const {
		customFormat = null,
		includeTime = false,
		includeTimezone = false,
		separator = ' / ',
		timezone = undefined,
	} = options;

	// Convert to UTC ISO string for consistent handling
	const utcDateTime = moment.utc( dateTimeStr ).toISOString();

	const format =
		customFormat ||
		`${ window.wcpaySettings.dateFormat }${
			includeTime
				? `${ separator }${ window.wcpaySettings.timeFormat }`
				: ''
		}`;

	return dateI18n(
		includeTimezone ? addTimezone( format, utcDateTime, timezone ) : format,
		utcDateTime,
		timezone
	);
}

/**
 * Formats a Unix timestamp according to WordPress settings.
 * The input timestamp is converted to UTC for consistent handling across timezones.
 *
 * @param timestamp - Unix timestamp (seconds since epoch)
 * @param options   - Formatting options
 */
export function formatDateTimeFromTimestamp(
	timestamp: number,
	options: FormatDateTimeOptions = {}
): string {
	const {
		customFormat = null,
		includeTime = false,
		includeTimezone = false,
		separator = ' / ',
		timezone = undefined,
	} = options;

	// Convert to UTC ISO string for consistent handling
	const utcDateTime = moment.unix( timestamp ).utc().toISOString();

	const format =
		customFormat ||
		`${ window.wcpaySettings.dateFormat }${
			includeTime
				? `${ separator }${ window.wcpaySettings.timeFormat }`
				: ''
		}`;

	return dateI18n(
		includeTimezone ? addTimezone( format, utcDateTime, timezone ) : format,
		utcDateTime,
		timezone
	);
}

const dayInMs = 86400000;

/**
 * Formats the day of a payout according to WordPress settings.
 *
 * A bank payout's date is a calendar day, given as midnight UTC. Converting it
 * to the site timezone would show the day before in any site west of UTC. An
 * instant payout's date is the moment it was made, so it follows the site
 * timezone as every other moment does.
 *
 * @param date - Milliseconds since the epoch, or a UTC date time string in YYYY-MM-DD HH:MM:SS format
 */
export function formatPayoutDate( date: number | string ): string {
	const payoutDate = moment.utc( date );
	const isCalendarDay = payoutDate.valueOf() % dayInMs === 0;

	return formatDateTimeFromString( payoutDate.toISOString(), {
		timezone: isCalendarDay ? 'UTC' : undefined,
	} );
}
