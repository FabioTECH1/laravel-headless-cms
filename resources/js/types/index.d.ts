export interface Auth {
    user: User | null;
    permissions: string[];
    roles: string[];
}

export type AppPageProps<T extends Record<string, unknown> = Record<string, unknown>> = T & {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    flash?: { success?: string | null; error?: string | null; token?: string | null };
    contentTypes: Array<{
        id: string;
        name: string;
        slug: string;
    }>;
};

export interface User {
    is_admin: boolean;
    can_access_admin: boolean;
    id: string;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}
