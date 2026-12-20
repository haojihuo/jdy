import { createRouter, createWebHistory } from 'vue-router'
import FlowDesignerPage from '../views/FlowDesignerPage.vue'
import FlowListPage from '../views/FlowListPage.vue'

const base = import.meta.env.BASE_URL

export const router = createRouter({
  history: createWebHistory(base),
  routes: [
    {
      path: '/',
      name: 'flow-list',
      component: FlowListPage,
    },
    {
      path: '/designer',
      name: 'flow-designer',
      component: FlowDesignerPage,
    },
  ],
})
