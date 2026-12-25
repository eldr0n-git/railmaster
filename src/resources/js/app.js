import { createApp } from 'vue';
import Calculator from './components/Calculator.vue';

const el = document.getElementById('app');
if (el) {
    createApp(Calculator).mount(el);
}
