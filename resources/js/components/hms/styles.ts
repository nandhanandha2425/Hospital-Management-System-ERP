/** Native <select> styled to match the shared Input component. */
export const selectClass =
    'flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-base ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 md:text-sm';

export const textareaClass =
    'flex min-h-24 w-full rounded-md border border-input bg-background px-3 py-2 text-base ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 read-only:bg-muted md:text-sm';

/** Minimum 44px touch targets for the tablet screens. Pass to Button / Input via :class. */
export const touchButton = 'min-h-11 min-w-11 px-5 text-base';
export const touchInput = 'h-11 text-base md:text-base';
export const touchSelect = 'h-11 text-base md:text-base';
