import { defineStore } from "pinia";
import { cancelReasons, format, Slot } from "@stores/dicts";
import * as dayjs from 'dayjs'
import { ResponsibleInfo } from "@stores/responsibles";
import { reactive, Ref, ref } from "vue";
import { deleteRequest, getRequest, getTimeString, notify, postRequest, putRequest } from "@/functions";
import { WorkerInfo } from "@stores/workers";
import { AxiosResponse } from "axios";
import { SelectValue } from "ant-design-vue/es/select/index";
import { now } from "moment";
import { useLogsStore } from "./logs";
import { usePlansStore } from "./productsPlans";

// Интерфейсы

/**
 * Независимые параметры линий
 */
export type LinesDefault = {
    lines_default_id?: number;
    line_id?: number;
    perfomance?: number | null;
    workers_count?: number | null;
    prep_time?: number | null;
    after_time?: number | null;
};

export type LineInfo = {
    line_id?: number,
    title: string,
    color?: string,
    type_id: number,
    return_type?: number | null,
    use_dating?: boolean,
    can_repeat?: boolean,
    defaults?: LinesDefault | null,
    calc_boil?: boolean,
    pack_categories?: string[] | null,
    count_current?: number,
    line_extra_id?: number,
    workers_count: number,
    work_time: Slot,
    down_from?: dayjs.Dayjs,
    cancel_reason?: number,
    master?: number,
    engineer?: number,
    prep_time: number,
    after_time: number,
    prep_as_def?: boolean,
    after_as_def?: boolean,
    extra_title?: string,
    detector: Detector,
    date: dayjs.Dayjs,
    isDay: boolean,
    edit: boolean,
    has_plans: Ref<boolean>,
    version: number
};

type Detector = {
    line_extra_id?: number, //TODO ХЗ, надо ли оно тут вообще
    has_detector: boolean,
    detector_start?: dayjs.Dayjs,
    detector_end?: dayjs.Dayjs
};

export const useLinesStore = defineStore('lines', () => {
    // TODO написать доку
    const lines = ref<LineInfo[]>([]);

    async function _load(): Promise<void> {
        lines.value = (await getRequest('/api/lines/get')).map(el => {
            return serialize(el);
        });
    }

    async function _create(line: LineInfo) {
        await postRequest('/api/lines/create', unserialize(line), (response: AxiosResponse) => {
            let data = response.data;
            if (data.line_id) {
                line.line_id = data.line_id;
                line.line_extra_id = data.line_extra_id;
            }
        });
    }
    async function _update(line: LineInfo) {
        await putRequest('/api/lines/update', unserialize(line), (r: AxiosResponse) => {
            if (r.data.log_id) {
                useLogsStore().logs.push(r.data);
            }
        });
    }

    async function _delete(line: LineInfo) {
        await deleteRequest('/api/lines/delete', { line_id: line.line_id });
        splice(line.line_id!);
    }

    /** Массовое обновление правил линий (lines + lines_defaults) из окна «Производство» */
    async function _bulkUpdateRules(lineIds: number[], fields: Record<string, any>): Promise<void> {
        try {
            await postRequest('/api/lines/bulk-update', { line_ids: lineIds, fields });
            await _load();
        } catch (err: any) {
            notify('error', err?.response?.data?.error ?? 'Ошибка сохранения');
        }
    }

    /** Удаление линий из окна «Производство» по id */
    async function deleteRules(lineIds: number[]): Promise<void> {
        let ok = true;
        for (const id of lineIds) {
            try {
                await deleteRequest('/api/lines/delete', { line_id: id });
            } catch (err: any) {
                ok = false;
                notify('error', err?.response?.data?.error ?? 'Ошибка удаления');
            }
        }
        if (ok) await _load();
    }

    async function _sendStop(line: LineInfo, reason?: number | undefined): Promise<void> {
        await putRequest('/api/lines/down', {
            line_id: line.line_id!,
            reason: reason ? reason : ''
        }, (response: AxiosResponse) => {
            if (reason) {
                line.down_from = dayjs.default();
            } else {
                line.down_from = undefined;
            }
        });
    }

    function splice(id: number): void {
        lines.value = lines.value.filter((n) => n.line_id != id);
        return;
    };

    function getByID(line_id: number) {
        return lines.value.find((el) => el.line_id == line_id);
    }

    function getIfDone(line: LineInfo): boolean {
        let timeString = getTimeString();
        if ((line.work_time.started_at <= timeString
            &&
            line.work_time.ended_at >= timeString) ||
            !timeString.isSame(dayjs.default(), 'day')
        ) {
            return false;
        }
        return true;
    }

    function add(): LineInfo {
        const newLine: LineInfo = {
            edit: true,
            work_time: {
                started_at: dayjs.default(sessionStorage.getItem('date'), 'YYYY-MM-DD').startOf('day'),
                ended_at: dayjs.default(sessionStorage.getItem('date'), 'YYYY-MM-DD').endOf('day'),
            },
            title: 'Новая линия',
            workers_count: 0,
            type_id: 1,
            return_type: null,
            use_dating: false,
            can_repeat: false,
            defaults: {} as LinesDefault,
            prep_time: 0,
            after_time: 0,
            prep_as_def: false,
            after_as_def: false,
            detector: {
                has_detector: false
            } as Detector,
            version: 1,
            date: dayjs.default(sessionStorage.getItem('date'), 'y-m-d'),
            isDay: Boolean(Number(sessionStorage.getItem('isDay'))),
            has_plans: ref(false)
        }
        lines.value.push(newLine);
        return newLine;
    }

    function serialize(line: any): LineInfo {
        line.edit = false;
        line.color = ref(line.color);
        line.showDelete = ref(false);
        line.date = dayjs.default(line.date);
        const isNight = sessionStorage.getItem('isDay') == '0';
        line.work_time = ref({
            // Временный фикс, TODO!!! — если окно не заполнено, берём окно упаковки
            started_at: (line.started_at
                ? dayjs.default(line.started_at)
                : dayjs.default(line.date).set('hour', isNight ? 20 : 8).set('minute', 0).set('second', 0))
                .set('date', line.date.get('date'))
                .set('month', line.date.get('month'))
                .set('year', line.date.get('year')),
            ended_at: (line.ended_at
                ? dayjs.default(line.ended_at)
                : dayjs.default(line.date).set('hour', isNight ? 8 : 20).set('minute', 0).set('second', 0).add(1, 'day'))
                .set('date', line.date.get('date'))
                .set('month', line.date.get('month'))
                .set('year', line.date.get('year'))
                .add(isNight ? 1 : 0, 'day')
        });
        line.detector = ref({
            has_detector: Boolean(line.has_detector),
            detector_start: line.detector_start,
            detector_end: line.detector_end
        });
        line.has_plans = ref(Boolean(line.has_plans));
        line.defaults = line.defaults ?? {} as LinesDefault;
        line.version = 1;
        delete line.started_at, line.ended_at, line.has_detector, line.detector_start, line.detector_end;
        return line as LineInfo;
    }

    function unserialize(line: LineInfo) {
        const item = JSON.parse(JSON.stringify(line));
        item.started_at = line.work_time.started_at.format(format);
        item.ended_at = line.work_time.ended_at.format(format);

        item.prep_as_def = line.prep_as_def;
        item.after_as_def = line.after_as_def;

        // Отправляем всегда, чтобы очистка дропдауна (null) сохранялась на бэке
        item.return_type = line.return_type ?? null;
        item.use_dating = line.use_dating ?? false;

        item.has_detector = line.detector.has_detector;
        item.detector_start = line.detector.detector_start?.format(format);
        item.detector_end = line.detector.detector_end?.format(format);
        item.date = line.date.format('YYYY-MM-DD');
        if (item.cancel_reason != null) {
            item.cancel_reason_string = cancelReasons[item.cancel_reason-1]['label'];
        }
        delete item.detector, item.work_time, item.version;
        return item;
    }

    const updateVersion = (lineId: number) => {
        if (lineId == -1) {
            return;
        }
        const line = lines.value.find(l => l.line_id === lineId);
        if (line) {
            // Получаем отсортированные планы и обновляем время работы линий
            let plans = usePlansStore().getByLine(lineId);
            if (plans.length > 0) {
                line.work_time.started_at = plans[0].started_at.subtract(line.prep_time, 'minute');
                line.work_time.ended_at = plans[plans.length - 1].ended_at.add(line.after_time, 'minute');
            }
            line.version = (line.version || 0) + 1; // Инкрементим версию

        }
    };
    const bumpVersion = (lineId: number) => {
        if (lineId == -1) {
            return;
        }
        const line = lines.value.find(l => l.line_id === lineId);
        if (line) {
            line.version = (line.version || 0) + 1;
        }
    };
    return { lines, _load, _create, _update, _delete, _bulkUpdateRules, deleteRules, _sendStop, getIfDone, add, splice, getByID, updateVersion, bumpVersion }
})
