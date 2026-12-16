import axios, { AxiosResponse } from "axios";
import * as dayjs from "dayjs";
import { notification } from "ant-design-vue";
import { Ref } from "vue";

function handleResponse(r: AxiosResponse) {
    let data = r.data;
    if (data && data.error) {
        notify('error', data.error);
        return;
    }
    if (data && data.message) {
        notify(data.message.type, data.message.title);
        return;
    }
}

export async function getRequest(url: string): Promise<any> {
    return new Promise((resolve, reject) => {
        axios.get(url, { withCredentials: true })
            .then(response => {
                resolve(response.data);
            })
            .catch((err) => {
                reject(err);
            });
    })
}

export async function postRequest(
    url: string,
    data: any,
    thenHandler: Function | undefined = undefined,
    errHandler: Function | undefined = undefined
): Promise<any> {
    return new Promise((resolve, reject) => {
        axios.post(url, data, { withCredentials: true })
            .then(response => {
                if (thenHandler) thenHandler(response);
                handleResponse(response);
                resolve(response.data);
            })
            .catch((err) => {
                if (errHandler) errHandler(err);
                handleResponse(err.response);
                reject(err);
            })
    })
}

export async function putRequest(
    url: string,
    data: any,
    thenHandler: Function | undefined = undefined,
    errHandler: Function | undefined = undefined
): Promise<any> {
    return new Promise((resolve, reject) => {
        axios.put(url, data, { withCredentials: true })
            .then(response => {
                if (thenHandler) thenHandler(response);
                handleResponse(response);
                resolve(response.data);
            })
            .catch((err) => {
                if (errHandler) errHandler(err);
                handleResponse(err.response);
                reject(err);
            })
    })
}

export async function deleteRequest(
    url: string,
    data: any,
    thenHandler: Function | undefined = undefined,
    errHandler: Function | undefined = undefined
): Promise<any> {
    return new Promise((resolve, reject) => {
        axios.delete(url, { withCredentials: true, data: data })
            .then(response => {
                if (thenHandler) thenHandler(response);
                handleResponse(response);
                resolve(response.data);
            })
            .catch((err) => {
                if (errHandler) errHandler(err);
                handleResponse(err.response);
                reject(err);
            })
    })
}

/**
 * Числовое поле/выражение реестра продукции (amount2parts, parts2kg, kg2boil):
 * может содержать арифметику («1.02*0.99/147», «(6043/2880)») — её же бэк
 * встраивает в формулы xlsx. Раньше здесь был eval(): в ES-модуле (strict mode)
 * eval("010") бросает "Octal literals are not allowed in strict mode";
 * функции через Function остаются sloppy mode — как старый PHP-eval на бэке.
 */
export function calc(expr: string | number | null | undefined): number {
    if (expr === null || expr === undefined || expr === '') return 0;
    return Function('return (' + expr + ')')();
}

export function getTimeString(): dayjs.Dayjs {
    let date = dayjs.default(sessionStorage.getItem('date'), 'YYYY-MM-DD'),
        time = dayjs.default(),
        isDay = Boolean(Number(sessionStorage.getItem('isDay')));
    
    if (time.hour() > 0 && time.hour() < 8 && isDay == false) {
        date = date.add(1, 'day');
    }

    return dayjs.default(
        `${date.format('YYYY-MM-DD')} ${time.hour()}:${time.minute()}:${time.second()}`,
        'YYYY-MM-DD HH:mm:ss'
    );
}

export function isSessionToday(): boolean {
    const date = sessionStorage.getItem('date');
    if (!date) {
        return true;
    }
    return dayjs.default(date, 'YYYY-MM-DD').isSame(dayjs.default(), 'day');
}

export function notify(type: string, message: string) {
    const n = () => {
        notification[type]({
            message: message
        });
    }
    n();
    return;
}

export function getNextElement(cursorPosition: number, currentElement: Element) {
    if (!currentElement) {
        return null;
    }
    // Получаем объект с размерами и координатами
    const currentElementCoord = currentElement.getBoundingClientRect();
    // Находим вертикальную координату центра текущего элемента
    const currentElementCenter = currentElementCoord.y + currentElementCoord.height / 2;
    // Если курсор выше центра элемента, возвращаем текущий элемент
    // В ином случае — следующий DOM-элемент
    const nextElement = (cursorPosition < currentElementCenter) ?
        currentElement :
        currentElement.nextElementSibling;
    return nextElement;
}

export interface SelectOption {
    key: number,
    label: string,
    value: string
};

export function scrollToTop(container: Ref<HTMLElement|null>) {
    if (!container.value) {
        return;
    }

    setTimeout(() => {
        container.value?.scrollTo({
            top: 0,  // Прокрутка вверх (если нужно вниз — используйте `scrollHeight`)
            behavior: 'smooth'
        });
    }, 100);
}

// ИД категорий, для которых использовать ЗМ
export const useZMCategories = [14, 16, 18, 19, 20];