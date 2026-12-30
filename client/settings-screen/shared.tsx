export type Settings = Record< string, unknown >;

export type EditProps = {
	data: Settings;
	onChange: ( edits: Settings ) => void;
};

export const isTestAccount = ( item: Settings ): boolean =>
	item.is_test_mode_onboarding === true;

export const isTestModeLocked = ( item: Settings ): boolean =>
	isTestAccount( item ) || item.is_dev_mode_enabled === true;

export const isTestModeActive = ( item: Settings ): boolean =>
	item.is_test_mode_enabled === true;
