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

export interface ManagedUser {
    id: number;
    name: string;
    email: string;
    staff_id: string | null;
    is_active: boolean;
    roles: string[];
    branches: { id: number; code: string }[];
}

export interface UserFormData {
    name: string;
    email: string;
    staff_id: string;
    roles: string[];
    branches: number[];
}
