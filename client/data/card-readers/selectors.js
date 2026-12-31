/** @format */

const EMPTY_OBJECT = {};

export const getCardReaderStats = ( state, id ) => {
	return state.readers[ id ] && state.readers[ id ].data
		? state.readers[ id ].data
		: EMPTY_OBJECT;
};

export const getCardReaderStatsError = ( state, id ) => {
	return state.readers[ id ] && state.readers[ id ].error
		? state.readers[ id ].error
		: EMPTY_OBJECT;
};

export const getCardReaders = ( state ) => {
	return state.readers && state.readers.list
		? state.readers.list
		: EMPTY_OBJECT;
};
