export interface RoleOption {
    name: string;
    label: string;
}

export interface BundleOption extends RoleOption {
    requires: string;
}

export interface BranchOption {
    id: number;
    name: string;
    code: string;
}

export interface DepartmentOption {
    id: number;
    name: string;
}

export interface ManagedUser {
    id: number;
    name: string;
    email: string;
    staff_id: string | null;
    /** Doctor specialty; null for non-doctors and for doctors with none assigned yet. */
    department_id: number | null;
    department: string | null;
    is_active: boolean;
    two_factor_required: boolean;
    two_factor_enrolled: boolean;
    roles: string[];
    branches: { id: number; code: string }[];
}

export type UserFormData = {
    name: string;
    email: string;
    staff_id: string;
    department_id: number | null;
    roles: string[];
    branches: number[];
};
