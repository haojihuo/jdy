import { createRouter, createWebHistory } from 'vue-router';

export const router = createRouter({
  history: createWebHistory('/s/'),
  routes: [
    { path: '/preview', name: 'preview', component: () => import('./views/PreviewView.vue') },
    { path: '/:code([A-Za-z0-9]{4,12})', name: 'fill', component: () => import('./views/FillView.vue'), props: true },
    { path: '/:pathMatch(.*)*', name: 'notfound', component: () => import('./views/NotFoundView.vue') },
  ],
  scrollBehavior: () => ({ top: 0 }),
});
