
"use client";

import { useState } from "react";
import { paginationRange } from "@/lib/pagination";

const allowedPageSizes = [5, 10, 25, 50];

export function useServerPagination(resetKey: string) {
    const [state, setState] = useState({
        key: resetKey,
        page: 1,
        pageSize: 10,
    });

    const page = state.key === resetKey
        ? state.page
        : 1;

    const pageSize = state.pageSize;

    function setPage(next: number) {
        setState({
            key: resetKey,
            page: Math.max(1, next),
            pageSize,
        });
    }

    function setPageSize(size: number) {
        if (!allowedPageSizes.includes(size)) {
            return;
        }

        setState({
            key: resetKey,
            page: 1,
            pageSize: size,
        });
    }

    function result<T>(items: T[], total: number) {
        return {
            ...paginationRange(total, page, pageSize),
            items,
            total,
            pageSize,
            setPage,
            setPageSize,
        };
    }

    return {
        page,
        pageSize,
        setPage,
        setPageSize,
        result,
    };
}
