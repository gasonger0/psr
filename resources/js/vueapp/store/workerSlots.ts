import * as dayjs from 'dayjs';
import { defineStore } from 'pinia';
import { reactive, ref, Ref } from 'vue';
import { getRequest, deleteRequest, notify, putRequest, postRequest, getTimeString, isSessionToday } from '../functions';
import { useWorkersStore, WorkerInfo } from './workers';
import { AxiosError, AxiosResponse } from 'axios';
import { LineInfo, useLinesStore } from './lines';
import { format } from './dicts';

export type WorkerSlot = {
    slot_id?: number,
    worker_id: number,
    line_id: number,
    // time_planned: dayjs.Dayjs
    started_at: dayjs.Dayjs,
    ended_at: dayjs.Dayjs,
    date: dayjs.Dayjs,
    isDay: boolean,
    no_show?: boolean,
    popover?: Ref<boolean>
};

export const useWorkerSlotsStore = defineStore('workersSlots', () => {
    const slots: Ref<WorkerSlot[]> = ref([]);


    /****** API ******/
    /**
     * Загружает данные в хранилище из БД
     */
    async function _load(): Promise<void> {
        slots.value = (await getRequest('/api/workers_slots/get')).map((el: WorkerSlot) => {
            return serialize(el);
        });
    }
    /**
     * Создаёт новый рабочий слот сотрудника
     * @param fields поля слота
     */
    async function _create(worker: WorkerInfo, line_id: number, plan: boolean): Promise<void> {
        if (line_id == -1) {
            return;
        }
        const ls = useLinesStore();
        let line = ls.getByID(line_id);
        let time = getTimeString();
        if (plan || !isSessionToday()) {
            time = line.work_time.started_at;
        }
        await postRequest('/api/workers_slots/create', {
            worker_id: worker.worker_id,
            line_id: line_id,
            started_at: time.format(format),
            ended_at: line.work_time.ended_at.format(format)
        },
            (r: AxiosResponse) => {
                slots.value.push(serialize(r.data));
                worker.current_line_id = line_id;
                worker.current_slot_id = r.data.slot_id;
            }
        )
    }
    async function _update(slot: WorkerSlot): Promise<void> {
        await putRequest('/api/workers_slots/update', unserialize(slot));
    }
    /**
     * Удалить работника со смены
     * @param rec Запись о слоте сотрудника
     * @param del 
     */
    async function _delete(rec: WorkerInfo, del: Boolean) {
        await deleteRequest('/api/workers_slots/delete', {
            slot_id: rec.current_slot_id,
            delete: del
        }, (response: AxiosResponse) => {
            if (del || !isSessionToday()) {
                const index = slots.value.findIndex((el: WorkerSlot) => el.slot_id == rec.current_slot_id);
                if (index >= 0) {
                    slots.value.splice(index, 1);
                }
                // splice(rec.current_slot_id);
            } else {
                let index = slots.value.findIndex(el => el.slot_id == rec.current_slot_id);
                slots.value[index].ended_at = getTimeString();
            }
            rec.current_slot_id = undefined;
            rec.current_line_id = undefined;
            notify('success', `Сотрудник ${rec.title} убран со смены`);
            return;
        });
    };
    /**
     * Пометить слот «не вышел на смену» — слот остаётся для отчёта,
     * но работник не считается работающим
     */
    async function _noShow(slot: WorkerSlot) {
        await putRequest('/api/workers_slots/no_show', {
            slot_id: slot.slot_id
        }, (r: AxiosResponse) => {
            slot.no_show = true;
            let worker = useWorkersStore().getByID(slot.worker_id);
            if (worker) {
                worker.current_line_id = undefined;
                worker.current_slot_id = undefined;
            }
            notify('success', 'Сотрудник помечен «не вышел»');
        });
    }

    async function _remove(rec: WorkerSlot) {
        await deleteRequest('/api/workers_slots/delete', {
            slot_id: rec.slot_id,
            delete: true
        }, (response: AxiosResponse) => {
            splice(rec.slot_id);
            return;
        }); 
    }
    /**
     * Замена работника на смене
     * @param old_worker 
     * @param new_worker 
     * @returns 
     */
    async function _replace(old_worker_id: number, new_worker_id: number) {
        const ws = useWorkersStore();
        let old_worker = ws.getByID(old_worker_id);
        let new_worker = ws.getByID(new_worker_id);
        return await putRequest('/api/workers_slots/replace', {
            slot_id: old_worker!.current_slot_id!,
            new_worker_id: new_worker!.worker_id
        }, async (r: AxiosResponse) => {
            old_worker!.popover = false;
            splice(old_worker!.current_slot_id!);
            slots.value.push(serialize(r.data))

            new_worker!.current_slot_id = r.data.slot_id;
            new_worker!.current_line_id = old_worker!.current_line_id;
            old_worker!.current_line_id = undefined;
            old_worker!.current_slot_id = undefined;
            return true;
        });
    };
    /**
     * Обновить слот (передвинуть сотрудника на другую линию)
     * @param old_worker_id 
     * @param new_worker_id 
     */
    async function _change(worker: WorkerInfo, line_id: number) {
        return await putRequest('/api/workers_slots/change', {
            old_slot_id: worker.current_slot_id,
            new_line_id: line_id
        },
            (r: AxiosResponse) => {
                slots.value.push(serialize(r.data));
                let old = slots.value.find(el => el.slot_id == worker.current_slot_id);
                old.ended_at = dayjs.default(r.data.started_at, format);
                worker.current_line_id = r.data.line_id;
                worker.current_slot_id = r.data.slot_id;
            });
    }

    /****** LOCAL ******/
    /**
     * Удалить слот из лоакального хранилища
     * @param id ИД слота
     */
    function splice(id: number): void {
        slots.value = slots.value.filter((n: WorkerSlot) => n.slot_id != id);
    };
    function getByWorker(id: number): WorkerSlot[] {
        return slots.value.filter((el: WorkerSlot) => el.worker_id == id);
    }
    async function add(line: LineInfo, worker_id: number) {
        slots.value.push({
            worker_id: worker_id,
            line_id: line.line_id,
            // time_planned: dayjs.default(),
            started_at: line.work_time.started_at,
            ended_at: line.work_time.ended_at,
            isDay: line.isDay,
            date: line.date
        });

        let slot = slots.value.at(slots.value.length-1);
        await postRequest('/api/workers_slots/create', unserialize(slot),
            (r: AxiosResponse) => {
                slot.slot_id = r.data.slot_id;
            });
        return slot;
    }
    function serialize(slot: WorkerSlot): WorkerSlot {
        slot.started_at = dayjs.default(slot.started_at, format);
        slot.ended_at = dayjs.default(slot.ended_at, format);
        slot.popover = ref(false);
        return slot as WorkerSlot;
    }
    function unserialize(slot: WorkerSlot) {
        if (sessionStorage.getItem("isDay") == "0") {
            // dayjs иммутабельны: результат add/subtract нужно перезаписывать, иначе корректировка через полночь — no-op
            if (slot.ended_at.isBefore(slot.started_at)) {
                // Ситуация: 02/01 23:59 - 02/01 05:00
                slot.ended_at = slot.ended_at.add(1, "day");
            } else if (Math.abs(slot.ended_at.diff(slot.started_at, 'hour')) > 13) {
                // Ситуация: 01/02 22:49 - 02/02 22:54
                slot.ended_at = slot.ended_at.subtract(1, "day");
            }
        }
        let payload = JSON.parse(JSON.stringify(slot));

        payload.started_at = slot.started_at.format(format);
        payload.ended_at = slot.ended_at.format(format);
        return payload;
    }

    function getCurrent(): WorkerSlot[] {
        // В сторе лежат только слоты текущей смены (withSession на бэке),
        // поэтому для будущих смен «текущие» = все слоты смены.
        // Слоты-прогулы не делают работника «на линии»
        return slots.value.filter(el => !el.no_show);
    }

    return {
        slots,
        add,
        _load,
        _create,
        _update,
        _delete,
        _noShow,
        _remove,
        _change,
        _replace,
        getByWorker,
        getCurrent
    };
});