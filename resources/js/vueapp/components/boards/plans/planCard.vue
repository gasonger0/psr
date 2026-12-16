<script setup lang="ts">
import { useProductsStore } from '@/store/products';
import { ProductPlan, usePlansStore } from '@/store/productsPlans';
import { useProductsSlotsStore } from '@/store/productsSlots';
import { Card, Tooltip } from 'ant-design-vue';
import { computed, onBeforeMount, onUpdated, Ref, ref } from 'vue';
import { ClockCircleOutlined, DeleteOutlined, EditOutlined, WarningOutlined } from '@ant-design/icons-vue';
import { useModalsStore } from '@/store/modal';
import { productsTabs } from '@/store/dicts';
import { calc } from '@/functions';

const props = defineProps({
    data: {
        type: Object as () => ProductPlan,
        required: true
    }
});
const modal = useModalsStore();

let slot = useProductsSlotsStore().getById(props.data.slot_id);
let product = useProductsStore().getByID(slot.product_id);
const parent = usePlansStore().plans.find((el: ProductPlan) => el.plan_product_id == props.data.parent);
const offset: Ref<number> = ref(0);

const boils = computed((): number => {
    return Number(
        (props.data.amount *
            calc(product.kg2boil) *
            calc(product.amount2parts) *
            calc(product.parts2kg)).toFixed(2)
    );
});
const beforeEdit = () => {
    if (slot.type_id == 1 && props.data && props.data.plan_product_id) {
        modal.boils[props.data.plan_product_id] = boils.value;
    };
    emit('edit', props.data);
}
const getOffset = () => {
    if (parent) {
        let time = props.data.started_at.diff(parent.started_at, 'minutes');
        offset.value = time;
    }
};

onBeforeMount(() => {
    if (slot && slot.type_id == 1 && props.data && props.data.plan_product_id && boils.value) {
        modal.boils[props.data.plan_product_id] = boils.value;
    }
    getOffset();
});

onUpdated(() => {
    getOffset();
});

const emit = defineEmits<{
    (e: 'edit', payload: ProductPlan): void;
}>();
</script>
<template>
    <Card class="draggable-card" :data-id="data.plan_product_id" :key="data.plan_product_id" draggable="true">
        <template #title>
            <div class="plan_card" v-if="data.started_at">
                <span>
                    {{ data.started_at.format('HH:mm') }} - {{ data.ended_at.format('HH:mm') }}
                </span>
                <Tooltip title="Убрать из плана">
                    <DeleteOutlined class="icon delete" @click="usePlansStore()._delete(data)" />
                </Tooltip>
                <Tooltip title="Редактировать">
                    <EditOutlined class="icon edit" @click="beforeEdit" />
                </Tooltip>
                <Tooltip v-if="offset != 0 && offset != parent.delay" :title="`Интервал от варки не соблюдён, ${offset} вместо ${parent.delay}`">
                    <WarningOutlined class="icon delete" />
                </Tooltip>
            </div>
        </template>
        <span style="color: grey;">{{ productsTabs[slot?.type_id] ?? 'Неопределено'}}</span>
        <br>
        <b v-if="slot.type_id == 1">Количество варок: {{ boils.toFixed(2) }}<br></b>
        <b style="margin-bottom: 10px;display: block;">Объём изготовления: {{ data.amount }}</b>
        <!-- <br> -->
        <span style="white-space: break-spaces;">{{ product.title }}</span>
    </Card>
</template>