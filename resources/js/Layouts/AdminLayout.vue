<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import ToastContainer from '@/Components/ToastContainer.vue';
import { index as contentIndex } from '@/routes/admin/content';
import { index as usersIndex } from '@/routes/admin/users';
import { usePermissions } from '@/composables/usePermissions';

import { onMounted, onUnmounted, ref, watch } from 'vue';
import Modal from '@/Components/Modal.vue';
const drawerOpen = ref(false);
const page = usePage();
watch(() => page.url, () => drawerOpen.value = false);
const wide = () => { if (window.innerWidth >= 768) drawerOpen.value = false; };
onMounted(() => window.addEventListener('resize', wide));
onUnmounted(() => window.removeEventListener('resize', wide));

const { can, isSuperAdmin } = usePermissions();
</script>

<template>
    <div class="h-screen w-full bg-gray-50 dark:bg-gray-900 flex">
        <!-- Sidebar -->
        <aside class="hidden md:flex shrink-0 w-64 bg-white dark:bg-gray-800 border-r border-gray-200 dark:border-gray-700 flex flex-col">
            <div class="h-16 flex items-center px-6 border-b border-gray-200 dark:border-gray-700">
                <span class="text-lg font-bold text-gray-900 dark:text-white">Laravel Headless CMS</span>
            </div>

            <nav class="flex-1 overflow-y-auto px-4 py-4 space-y-1">
                <Link href="/admin/dashboard"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url === '/admin/dashboard' }">
                    Dashboard
                </Link>

                <div class="pt-4 pb-2">
                    <p class="px-2 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                        Content Types
                    </p>
                </div>
                <div v-for="type in $page.props.contentTypes" :key="type.id">
                    <Link :href="contentIndex.url(type.slug)"
                        class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                        :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith(`/admin/content/${type.slug}`) }">
                        {{ type.name }}
                    </Link>
                </div>



                <div class="pt-4 pb-2">
                    <p class="px-2 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                        System
                    </p>
                </div>

                <Link v-if="can('view-users')" :href="usersIndex.url()"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/users') }">
                    Users
                </Link>

                <Link v-if="can('view-schema')" href="/admin/schema"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url === '/admin/schema' || $page.url === '/admin/schema/create' }">
                    Schema Builder
                </Link>

                <Link v-if="can('view-media')" href="/admin/media-library"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/media') }">
                    Media Library
                </Link>

                <!-- Roles (Super Admin only) -->
                <Link v-if="isSuperAdmin()" href="/admin/roles"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/roles') }">
                    Roles & Permissions
                </Link>

                <!-- Webhooks (Super Admin only) -->
                <Link v-if="isSuperAdmin()" href="/admin/webhooks"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/webhooks') }">
                    Webhooks
                </Link>

                <Link v-if="can('view-settings')" href="/admin/settings"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/settings') }">
                    Settings
                </Link>
            </nav>
        </aside>

        <!-- Main Content -->
        <div class="min-w-0 flex-1 flex flex-col overflow-hidden">
            <!-- Header -->
            <header
                class="h-16 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700 flex items-center justify-end px-6">
                <button type="button" class="md:hidden mr-auto px-3 py-2" aria-label="Open navigation" aria-controls="mobile-navigation" :aria-expanded="drawerOpen" @click="drawerOpen = true">Menu</button>
                <Link href="/admin/logout" method="post" as="button"
                    class="text-sm font-medium text-gray-700 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white">
                    Logout
                </Link>
            </header>

            <!-- Page Content -->
            <main class="flex-1 overflow-auto">
                <slot />
            </main>
        </div>
    </div>
    <Modal drawer :show="drawerOpen" title="Navigation" max-width="sm" @close="drawerOpen = false">
        <div id="mobile-navigation" class="h-full flex flex-col"><button data-safe-focus class="px-6 py-3" @click="drawerOpen = false">Close navigation</button>
            <nav @click="drawerOpen = false" class="flex-1 overflow-y-auto px-4 py-4 space-y-1">
                <Link href="/admin/dashboard"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url === '/admin/dashboard' }">
                    Dashboard
                </Link>

                <div class="pt-4 pb-2">
                    <p class="px-2 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                        Content Types
                    </p>
                </div>
                <div v-for="type in $page.props.contentTypes" :key="type.id">
                    <Link :href="contentIndex.url(type.slug)"
                        class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                        :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith(`/admin/content/${type.slug}`) }">
                        {{ type.name }}
                    </Link>
                </div>



                <div class="pt-4 pb-2">
                    <p class="px-2 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                        System
                    </p>
                </div>

                <Link v-if="can('view-users')" :href="usersIndex.url()"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/users') }">
                    Users
                </Link>

                <Link v-if="can('view-schema')" href="/admin/schema"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url === '/admin/schema' || $page.url === '/admin/schema/create' }">
                    Schema Builder
                </Link>

                <Link v-if="can('view-media')" href="/admin/media-library"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/media') }">
                    Media Library
                </Link>

                <!-- Roles (Super Admin only) -->
                <Link v-if="isSuperAdmin()" href="/admin/roles"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/roles') }">
                    Roles & Permissions
                </Link>

                <!-- Webhooks (Super Admin only) -->
                <Link v-if="isSuperAdmin()" href="/admin/webhooks"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/webhooks') }">
                    Webhooks
                </Link>

                <Link v-if="can('view-settings')" href="/admin/settings"
                    class="flex items-center px-2 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 group"
                    :class="{ 'bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-white': $page.url.startsWith('/admin/settings') }">
                    Settings
                </Link>
            </nav></div>
    </Modal>
    <ToastContainer />
</template>
