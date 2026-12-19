<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import Notice from '@/components/patient/Notice.vue';
import { cn } from '@/lib/utils';
import type { PortalPageProps } from '@/types/patient';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { CalendarDays, FileText, House, LifeBuoy, LogOut, Receipt, UserRound } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * Patient portal frame: white and green, large tap targets, "Need help?" always in the header.
 * Signed-in patients get the five sections as a bottom bar on phones and a top bar on wider screens.
 */
const props = withDefaults(defineProps<{ title: string; nav?: boolean }>(), { nav: true });

const page = usePage<PortalPageProps & { name: string }>();
const portal = computed(() => page.props.portal);
const signedIn = computed(() => Boolean(portal.value?.signed_in));
const showNav = computed(() => props.nav && signedIn.value);

const items = [
    { label: 'Home', href: '/patient', icon: House, exact: true },
    { label: 'Appointments', href: '/patient/appointments', icon: CalendarDays },
    { label: 'Records', href: '/patient/records', icon: FileText },
    { label: 'Bills', href: '/patient/bills', icon: Receipt },
    { label: 'Profile', href: '/patient/profile', icon: UserRound },
];

function isActive(item: { href: string; exact?: boolean }): boolean {
    const path = page.url.split('?')[0];
    return item.exact ? path === item.href : path === item.href || path.startsWith(item.href + '/');
}
</script>

<template>
    <Head :title="title" />
    <div class="min-h-svh bg-background text-foreground" :class="showNav ? 'pb-24 md:pb-8' : 'pb-8'">
        <header class="sticky top-0 z-20 border-b border-border bg-background/95 backdrop-blur">
            <div class="mx-auto flex max-w-3xl items-center gap-3 px-4 py-3">
                <Link :href="signedIn ? '/patient' : '/patient/sign-in'" class="flex min-h-12 items-center gap-2 rounded-md font-semibold">
                    <span class="flex size-9 items-center justify-center rounded-md bg-primary text-primary-foreground">
                        <AppLogoIcon class="size-5 fill-current" />
                    </span>
                    <span class="leading-tight">
                        <span class="block text-base">Patient portal</span>
                        <span class="block text-xs font-normal text-muted-foreground">{{ page.props.name }}</span>
                    </span>
                </Link>
                <div class="ml-auto flex items-center gap-1">
                    <Link
                        href="/patient/help"
                        class="inline-flex min-h-12 items-center gap-2 rounded-md px-3 text-base font-semibold text-primary hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        <LifeBuoy class="size-5" aria-hidden="true" />
                        Need help?
                    </Link>
                    <Link
                        v-if="signedIn"
                        href="/patient/sign-out"
                        method="post"
                        as="button"
                        class="inline-flex min-h-12 items-center gap-2 rounded-md px-3 text-base text-muted-foreground hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        <LogOut class="size-5" aria-hidden="true" />
                        <span class="hidden sm:inline">Sign out</span>
                        <span class="sr-only sm:hidden">Sign out</span>
                    </Link>
                </div>
            </div>
            <nav v-if="showNav" aria-label="Patient sections" class="mx-auto hidden max-w-3xl gap-1 px-4 pb-2 md:flex">
                <Link
                    v-for="item in items"
                    :key="item.href"
                    :href="item.href"
                    :aria-current="isActive(item) ? 'page' : undefined"
                    :class="
                        cn(
                            'inline-flex min-h-11 items-center gap-2 rounded-md px-3 text-base hover:bg-accent',
                            isActive(item) ? 'bg-secondary font-semibold text-secondary-foreground' : 'text-muted-foreground',
                        )
                    "
                >
                    <component :is="item.icon" class="size-5" aria-hidden="true" />
                    {{ item.label }}
                </Link>
            </nav>
        </header>

        <div v-if="portal?.test_sms" class="border-b border-amber-300 bg-amber-50 px-4 py-2 text-center text-sm text-amber-950">
            Test mode: no real SMS is sent. Codes appear in the
            <a href="/dev/sms" target="_blank" rel="noopener" class="font-semibold underline">test SMS inbox</a>.
        </div>

        <main class="mx-auto max-w-3xl px-4 py-6">
            <Notice v-if="portal?.flash" tone="success" class="mb-5">{{ portal.flash }}</Notice>
            <slot />
        </main>

        <nav
            v-if="showNav"
            aria-label="Patient sections"
            class="fixed inset-x-0 bottom-0 z-20 grid grid-cols-5 border-t border-border bg-background pb-[env(safe-area-inset-bottom)] md:hidden"
        >
            <Link
                v-for="item in items"
                :key="item.href"
                :href="item.href"
                :aria-current="isActive(item) ? 'page' : undefined"
                :class="
                    cn(
                        'flex min-h-16 flex-col items-center justify-center gap-1 text-xs',
                        isActive(item) ? 'font-semibold text-primary' : 'text-muted-foreground',
                    )
                "
            >
                <component :is="item.icon" class="size-6" aria-hidden="true" />
                {{ item.label }}
            </Link>
        </nav>
    </div>
</template>
