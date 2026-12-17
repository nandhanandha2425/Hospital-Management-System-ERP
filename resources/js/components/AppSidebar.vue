<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Activity, CalendarClock, CalendarDays, ClipboardList, LayoutGrid, UserRound, Users } from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const page = usePage<SharedData>();

// Hiding links is cosmetic: every route is enforced on the server.
const mainNavItems = computed<NavItem[]>(() => {
    const permissions = page.props.auth.permissions ?? [];
    const doctor = page.props.auth.roles?.includes('doctor');
    const items: Array<NavItem & { permission: string }> = [
        { title: 'Patients', href: '/patients/search', icon: UserRound, permission: 'patients.view' },
        { title: 'Appointments', href: '/appointments', icon: CalendarDays, permission: 'appointments.view' },
        { title: doctor ? 'My queue' : 'OPD desk', href: doctor ? '/opd/queue' : '/opd/desk', icon: ClipboardList, permission: 'queue.view' },
        { title: 'Vitals queue', href: '/vitals/queue', icon: Activity, permission: 'vitals.view' },
        { title: 'Staff accounts', href: '/admin/users', icon: Users, permission: 'users.manage' },
        { title: 'Doctor schedules', href: '/admin/doctor-schedules', icon: CalendarClock, permission: 'users.manage' },
    ];

    return [{ title: 'Dashboard', href: '/home', icon: LayoutGrid }, ...items.filter((item) => permissions.includes(item.permission))];
});
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('home.redirect')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
