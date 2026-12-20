<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import {
    Activity,
    BarChart3,
    BedDouble,
    CalendarClock,
    CalendarDays,
    ClipboardCheck,
    ClipboardList,
    FlaskConical,
    LayoutGrid,
    Pill,
    Receipt,
    Undo2,
    UserCheck,
    UserRound,
    Users,
} from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const page = usePage<SharedData>();

// Hiding links is cosmetic: every route is enforced on the server.
const mainNavItems = computed<NavItem[]>(() => {
    const permissions = page.props.auth.permissions ?? [];
    const doctor = page.props.auth.roles?.includes('doctor');
    const items: Array<NavItem & { permission: string }> = [
        { title: 'Patients', href: '/patients/search', icon: UserRound, permission: 'patients.view' },
        { title: 'Online sign-ups', href: '/reception/online-sign-ups', icon: UserCheck, permission: 'patients.portal.verify' },
        { title: 'Appointments', href: '/appointments', icon: CalendarDays, permission: 'appointments.view' },
        { title: doctor ? 'My queue' : 'OPD desk', href: doctor ? '/opd/queue' : '/opd/desk', icon: ClipboardList, permission: 'queue.view' },
        { title: 'Lab results', href: '/lab-results/mine', icon: FlaskConical, permission: 'lab.results.release' },
        { title: 'Ward and beds', href: '/ward', icon: BedDouble, permission: 'ipd.view' },
        { title: 'Vitals queue', href: '/vitals/queue', icon: Activity, permission: 'vitals.view' },
        { title: 'Lab worklist', href: '/lab/worklist', icon: FlaskConical, permission: 'lab.samples.collect' },
        { title: 'Result entry', href: '/lab-results/entry', icon: ClipboardList, permission: 'lab.results.enter' },
        { title: 'Approve results', href: '/lab-results/approvals', icon: ClipboardCheck, permission: 'lab.results.approve' },
        { title: 'Dispense queue', href: '/pharmacy/queue', icon: Pill, permission: 'prescriptions.dispense' },
        { title: 'Stock', href: '/pharmacy/stock', icon: Pill, permission: 'pharmacy.stock.view' },
        { title: 'Invoices', href: '/billing/invoices', icon: Receipt, permission: 'billing.invoices.view' },
        { title: 'Refunds', href: '/billing/refunds', icon: Undo2, permission: 'billing.refunds.request' },
        { title: 'Refunds to approve', href: '/billing/refunds?status=requested', icon: Undo2, permission: 'billing.refunds.approve' },
        { title: 'Daily reports', href: '/reports', icon: BarChart3, permission: 'reports.payments.view' },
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
